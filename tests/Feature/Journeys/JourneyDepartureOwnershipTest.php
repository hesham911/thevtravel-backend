<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Transportation\DriverLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Who owns what on a journey operation, and the figures that follow from it.
 *
 * A departure is one real day's work: one vehicle, one driver, one guide,
 * and one or more bookings travelling together. The fees for that work
 * belong to the departure. The price a customer agreed, and the cash a
 * driver takes from them, belong to the booking. The tests here exist
 * because getting that boundary wrong is silent: a merged departure pays
 * its driver and its guide once per booking, the margin report shows a loss
 * that never happened, and nothing in the system complains.
 *
 * The three shapes of operation, all in one mechanism and with no separate
 * data model for any of them:
 *
 *   one booking alone      the standalone operation. A private customer's
 *                          own van, or a single group party.
 *   several group bookings the merge — parties who agreed to share.
 *   a private booking on a
 *   shared departure       allowed only with a recorded authorization.
 */
class JourneyDepartureOwnershipTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private string $travelDate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        $this->travelDate = now()->addDays(14)->toDateString();
    }

    // ── Scenario C: a private customer put on a shared van ───────────────

    public function test_an_authorized_private_booking_joins_a_group_without_changing_its_agreement(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $this->assign($departure, $this->booking($journey, JourneyBookingType::Group, 4));

        $private = $this->booking($journey, JourneyBookingType::Private, 2);
        $agreement = [
            'type' => $private->booking_type,
            'price' => $private->original_price_amount,
            'breakdown' => $private->original_price_breakdown,
            'rate' => $private->egp_per_usd_used,
            'operating' => $private->operating_cost_usd,
        ];

        app(AssignBookingToDeparture::class)->handle($admin, $departure->fresh(), $private, [
            'authorization_note' => 'Customer agreed on the phone to share the minibus.',
        ]);

        $private = $private->fresh();

        // The operation is shared, and who allowed it is on the record.
        $this->assertSame($departure->getKey(), $private->journey_departure_id);
        $this->assertNotNull($private->shared_departure_authorized_at);
        $this->assertSame($admin->getKey(), $private->shared_departure_authorized_by_admin_id);
        $this->assertSame(
            'Customer agreed on the phone to share the minibus.',
            $private->shared_departure_authorization_note,
        );
        $this->assertSame($admin->getKey(), $private->sharedDepartureAuthorizedBy->getKey());

        // The customer's agreement is untouched: they are still a private
        // booking at the private price, with the quotation they were given.
        $this->assertSame($agreement['type'], $private->booking_type);
        $this->assertSame($agreement['price'], $private->original_price_amount);
        // assertEquals, not assertSame: MySQL stores a JSON object with its
        // keys in its own order, so the array comes back with the same
        // content in a different order. The content is the agreement.
        $this->assertEquals($agreement['breakdown'], $private->original_price_breakdown);
        $this->assertSame($agreement['rate'], $private->egp_per_usd_used);
        $this->assertSame($agreement['operating'], $private->operating_cost_usd);

        // And the van now carries six.
        $this->assertSame(6, $departure->fresh()->passengerCount());
        $this->assertFalse($departure->fresh()->isExclusivePrivate());
        $this->assertDatabaseHas('activity_log', [
            'description' => 'journey_departure.booking_assigned',
            'subject_id' => $departure->getKey(),
        ]);
    }

    public function test_sharing_without_a_recorded_reason_is_refused_in_both_directions(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();

        // A group van: the private customer is not quietly put on it.
        $shared = $this->departure($journey);
        $this->assign($shared, $this->booking($journey, JourneyBookingType::Group, 4));
        $private = $this->booking($journey, JourneyBookingType::Private, 2);

        try {
            app(AssignBookingToDeparture::class)->handle($admin, $shared->fresh(), $private);
            $this->fail('A private booking was shared with no authorization.');
        } catch (JourneyDepartureException) {
            $this->assertNull($private->fresh()->journey_departure_id);
            $this->assertNull($private->fresh()->shared_departure_authorized_at);
        }

        // A private customer's own van: nobody else is put on it either.
        $exclusive = $this->departure($journey);
        $this->assign($exclusive, $this->booking($journey, JourneyBookingType::Private, 2));
        $group = $this->booking($journey, JourneyBookingType::Group, 4);

        try {
            app(AssignBookingToDeparture::class)->handle($admin, $exclusive->fresh(), $group);
            $this->fail('A group booking joined a private van with no authorization.');
        } catch (JourneyDepartureException) {
            $this->assertNull($group->fresh()->journey_departure_id);
            $this->assertSame(2, $exclusive->fresh()->passengerCount());
        }
    }

    // ── Scenario B: the merge, and the fees it must not multiply ─────────

    public function test_a_merged_departure_owes_one_driver_fee_and_one_guide_fee(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $driver = Driver::factory()->create();
        $departure = $this->departure($journey);
        $first = $this->booking($journey, JourneyBookingType::Group, 4);
        $second = $this->booking($journey, JourneyBookingType::Group, 4);
        $this->assign($departure, $first);
        $this->assign($departure, $second);

        app(AssignJourneyDriver::class)->handle($departure->fresh(), $admin, $driver, ['fee_amount' => '400.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $admin, TourGuide::factory()->create(), ['fee_amount' => '600.00']);

        $this->assertSame('1000.00', app(JourneyDepartureCosting::class)->for($departure->fresh())->obligationsEgp());

        app(ConfirmJourneyBooking::class)->handle($first->fresh(), $admin);
        app(ConfirmJourneyBooking::class)->handle($second->fresh(), $admin);
        app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());

        // ONE earning for the day's work, not one per party on board.
        $this->assertSame('400.00', $departure->fresh()->transportation_fee_earned_egp);
        $this->assertSame('400.00', app(DriverLedger::class)->journeyTransportationEarnedEgp($driver->fresh()));
        // In pounds, beside the dollar balances and never inside them.
        $this->assertSame('400.00', app(DriverLedger::class)->balances($driver->fresh())->journeyTransportationPayableEgp);
        $this->assertSame(1, JourneyDeparture::query()->whereNotNull('transportation_fee_earned_egp')->count());

        // ONE guide obligation, discharged once. A second payment is refused
        // rather than quietly recorded against the same day.
        app(RecordTourGuidePayment::class)->handle($departure->fresh(), $admin);
        $this->assertSame('600.00', $departure->fresh()->tour_guide_paid_egp);

        try {
            app(RecordTourGuidePayment::class)->handle($departure->fresh(), $admin);
            $this->fail('The guide was paid twice for one day.');
        } catch (JourneyFinanceException) {
            $this->assertSame('600.00', $departure->fresh()->tour_guide_paid_egp);
        }
    }

    public function test_each_party_on_a_merged_departure_pays_its_own_bill(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $driver = Driver::factory()->create();
        $departure = $this->departure($journey);
        $first = $this->booking($journey, JourneyBookingType::Group, 4);
        $second = $this->booking($journey, JourneyBookingType::Group, 5);
        $this->assign($departure, $first);
        $this->assign($departure, $second);
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $admin, $driver, ['fee_amount' => '400.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $admin, TourGuide::factory()->create(), ['fee_amount' => '600.00']);
        foreach ([$first, $second] as $booking) {
            app(ConfirmJourneyBooking::class)->handle($booking->fresh(), $admin);
        }
        app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());

        $firstCollection = app(RecordJourneyCustomerCollection::class)->handle($first->fresh(), $admin, ['received_by' => CollectionRecipient::Driver]);
        $secondCollection = app(RecordJourneyCustomerCollection::class)->handle($second->fresh(), $admin, ['received_by' => CollectionRecipient::Driver]);

        // Two customers, two bills, each attributed to the party that paid
        // it — and each to the driver who was handed the cash.
        $this->assertSame($first->getKey(), $firstCollection->journey_booking_id);
        $this->assertSame($second->getKey(), $secondCollection->journey_booking_id);
        $this->assertSame($first->fresh()->payablePrice(), $firstCollection->amount);
        $this->assertSame($second->fresh()->payablePrice(), $secondCollection->amount);
        $this->assertNotSame($firstCollection->amount, $secondCollection->amount);
        $this->assertSame($driver->getKey(), $firstCollection->driver_id);
        $this->assertSame($driver->getKey(), $secondCollection->driver_id);
        $this->assertSame(2, JourneyCustomerCollection::query()->count());

        // The driver holds the sum of both, and is owed one fee.
        $balances = app(DriverLedger::class)->balances($driver->fresh());
        $expected = bcadd($firstCollection->amount, $secondCollection->amount, 2);
        $this->assertSame($expected, $balances->companyReceivable);
        // The customers' dollars and the driver's pounds, kept apart.
        $this->assertSame('0.00', $balances->driverPayable);
        $this->assertSame('400.00', $balances->journeyTransportationPayableEgp);

        // Neither party can be billed twice.
        try {
            app(RecordJourneyCustomerCollection::class)->handle($first->fresh(), $admin, ['received_by' => CollectionRecipient::Driver]);
            $this->fail('A party was billed twice.');
        } catch (JourneyFinanceException) {
            $this->assertSame(2, JourneyCustomerCollection::query()->count());
        }
    }

    // ── Cancellation against a committed operation ────────────────────────

    public function test_cancelling_one_party_leaves_the_days_single_obligation_alone(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $driver = Driver::factory()->create();
        $departure = $this->departure($journey);
        $staying = $this->booking($journey, JourneyBookingType::Group, 4);
        $leaving = $this->booking($journey, JourneyBookingType::Group, 4);
        $this->assign($departure, $staying);
        $this->assign($departure, $leaving);
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $admin, $driver, ['fee_amount' => '400.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $admin, TourGuide::factory()->create(), ['fee_amount' => '600.00']);
        app(RecordTourGuidePayment::class)->handle($departure->fresh(), $admin);

        app(CancelJourneyBooking::class)->handle($leaving->fresh(), $admin, 'Party could not travel.');

        $departure = $departure->fresh();

        // The party is gone from the van but still attached to the record,
        // and the operator is told to look at it.
        $this->assertSame(JourneyBookingStatus::Cancelled, $leaving->fresh()->status);
        $this->assertSame($departure->getKey(), $leaving->fresh()->journey_departure_id);
        $this->assertSame(4, $departure->passengerCount());
        $this->assertNotNull($departure->needs_review_at);

        // The day's fees are what somebody agreed with a driver and a guide.
        // They do not shrink because a customer dropped out, and the payment
        // already made to the guide is neither recovered nor repeated.
        $this->assertSame('400.00', $departure->agreed_transportation_fee_egp);
        $this->assertSame('600.00', $departure->agreed_guide_fee_egp);
        $this->assertSame('600.00', $departure->tour_guide_paid_egp);
        $this->assertNotNull($departure->tour_guide_paid_at);

        // The van still runs for the party that stayed, and the driver earns
        // the agreed fee once.
        app(ConfirmJourneyBooking::class)->handle($staying->fresh(), $admin);
        $completed = app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());

        $this->assertSame('400.00', $completed->transportation_fee_earned_egp);
        $this->assertSame('400.00', app(DriverLedger::class)->balances($driver->fresh())->journeyTransportationPayableEgp);
    }

    public function test_an_operation_nobody_travelled_on_cannot_be_completed(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $booking = $this->booking($journey, JourneyBookingType::Group, 4);
        $this->assign($departure, $booking);
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $admin, Driver::factory()->create(), ['fee_amount' => '400.00']);
        app(CancelJourneyBooking::class)->handle($booking->fresh(), $admin, 'Everybody cancelled.');

        $this->expectException(JourneyDepartureException::class);

        app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());
    }

    // ── An unagreed fee is unknown, not zero ─────────────────────────────

    public function test_an_unagreed_fee_leaves_the_realised_profit_unknown_rather_than_flattering(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $this->assign($departure, $this->booking($journey, JourneyBookingType::Group, 4));
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $admin, Driver::factory()->create(), ['fee_amount' => '400.00']);
        $this->recordDepartureExpense($departure->fresh(), 'Site permits', '10000.00', ['egp_per_usd' => '50.0000']);

        // A driver fee agreed, a guide fee not. The recorded expenses and the
        // revenue are both known, so it would be easy to subtract nothing for
        // the guide and report a healthy margin.
        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertTrue($economics->hasUnagreedObligations());
        // Not a cost of 200 with the guide treated as free: the realised cost
        // itself is unknown while an agreed fee is missing, because an
        // obligation nobody has agreed is not an obligation of zero.
        $this->assertNull($economics->actualCostEgp());
        $this->assertNull($economics->actualCostUsd());
        $this->assertNull($economics->actualProfitUsd());
        $this->assertSame('10000.00', $departure->fresh()->actualExpensesEgp());
        $this->assertContains(__('admin.journey_departures.unagreed_obligations_warning'), $economics->warnings);

        // Once the guide fee is agreed the figure is computable, and is the
        // revenue less the expenses and both fees, each once.
        app(AssignTourGuide::class)->handle($departure->fresh(), $admin, TourGuide::factory()->create(), ['fee_amount' => '600.00']);
        // And the journey's other budgeted expenses answered, because a
        // realised total is complete only once every applicable expense has
        // been entered or explicitly answered.
        $this->confirmNothingFurtherWasIncurred($departure);
        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertFalse($economics->hasUnagreedObligations());
        $this->assertSame('1000.00', $economics->obligationsEgp());
        $this->assertNotContains(__('admin.journey_departures.unagreed_obligations_warning'), $economics->warnings);
        // 10 000 of expenses plus the two fees (400 + 600) = 11 000 EGP,
        // which is 220 USD at the rate fixed on the departure.
        $this->assertSame('11000.00', $economics->actualCostEgp());
        $this->assertSame(
            bcsub($economics->revenueUsd, '220.00', 2),
            $economics->actualProfitUsd(),
        );
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    private function departure(Journey $journey): JourneyDeparture
    {
        return app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $this->travelDate);
    }

    private function booking(Journey $journey, JourneyBookingType $type, int $adults): JourneyBooking
    {
        return app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Party of '.$adults,
            'phone_country_code' => '+20',
            'phone_number' => '10'.fake()->numerify('########'),
            'travel_date' => $this->travelDate,
            'booking_type' => $type->value,
            'adults_count' => $adults,
        ], $this->journeyAdmin());
    }

    private function assign(JourneyDeparture $departure, JourneyBooking $booking): JourneyDeparture
    {
        return app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure->fresh(), $booking);
    }
}
