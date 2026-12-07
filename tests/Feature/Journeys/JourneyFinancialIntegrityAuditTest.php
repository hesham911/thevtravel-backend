<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\OverrideJourneyBookingPrice;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\RemoveBookingFromDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Journeys\CustomerCollectionStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Transportation\DriverLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyFinancialIntegrityAuditTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Notification::fake();
        $this->seedPermissions();
    }

    /**
     * A booking is paid in instalments, because customers pay in
     * instalments: a deposit on booking and the balance on the morning.
     *
     * The suite used to assert the opposite — that a part payment was
     * refused — which is why an administrator holding a family's 100 dollar
     * deposit had nowhere to record it and either left the booking showing
     * nothing collected or recorded the whole fare as received. Neither was
     * true, and the second put money on a driver's balance they had never
     * been handed.
     */
    public function test_a_private_booking_is_paid_in_instalments_and_reconciles_at_the_end(): void
    {
        $booking = $this->publicBooking($this->publishedJourney(), 'private', 1);
        $departure = $this->crewAndConfirm($booking);
        $this->assertSame('324.00', $booking->final_price_amount);
        $this->assertSame('324.00', $booking->outstandingCustomerAmount());
        $this->assertSame('240.00', $booking->operating_cost_usd);

        // The deposit. Recorded for what it is: part of the fare.
        $deposit = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), [
            'amount' => '100.00', 'received_by' => CollectionRecipient::Driver,
        ]);

        $this->assertSame('100.00', $deposit->amount);
        $this->assertSame(CustomerCollectionStatus::PartiallyPaid, $booking->fresh()->collectionStatus());
        $this->assertFalse($booking->fresh()->isCustomerCollected());
        $this->assertSame('224.00', $booking->fresh()->outstandingCustomerAmount());
        // Only what the driver actually took is on their balance.
        $this->assertSame('100.00', app(DriverLedger::class)->balances($departure->driver)->companyReceivable);

        // Over-collecting is still refused: the balance is the ceiling.
        try {
            app(RecordJourneyCustomerCollection::class)->handle($booking->fresh(), $this->journeyAdmin(), [
                'amount' => '300.00', 'received_by' => CollectionRecipient::Driver,
            ]);
            $this->fail('A payment larger than the balance was accepted.');
        } catch (JourneyFinanceException) {
            $this->assertSame('224.00', $booking->fresh()->outstandingCustomerAmount());
        }

        // The balance, on the morning. Defaults to exactly what is left.
        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking->fresh(), $this->journeyAdmin(), ['received_by' => CollectionRecipient::Driver]);
        $this->assertSame('224.00', $collection->amount);
        $this->assertSame(CustomerCollectionStatus::FullyPaid, $booking->fresh()->collectionStatus());
        app(RecordTourGuidePayment::class)->handle($departure, $this->journeyAdmin());
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());
        $departure = $departure->fresh();
        $balances = app(DriverLedger::class)->balances($departure->driver);

        $booking->refresh();
        $this->assertSame('324.00', $booking->collectedAmount());
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
        $this->assertSame('40.00', $departure->tour_guide_paid_egp);
        $this->assertSame('20.00', $departure->transportation_fee_earned_egp);
        // Both instalments, held by the driver, in dollars.
        $this->assertSame('324.00', $balances->companyReceivable);
        // Nothing in dollars: the transportation fee is a pound obligation and
        // is reported beside the USD balances, never summed into them.
        $this->assertSame('0.00', $balances->driverPayable);
        $this->assertSame('20.00', $balances->journeyTransportationPayableEgp);
        $this->assertSame('84.00', $booking->original_price_breakdown['profit']);
        $this->assertDatabaseHas('activity_log', ['description' => 'journey_collection.recorded', 'subject_id' => $collection->id]);
        Notification::assertNothingSent();
    }

    public function test_public_groups_share_fixed_costs_and_reconcile_recorded_actual_expenses(): void
    {
        $journey = $this->publishedJourney();
        $first = $this->publicBooking($journey, 'group', 4);
        $second = $this->publicBooking($journey, 'group', 4);
        $snapshots = [$first->original_price_breakdown, $second->original_price_breakdown];
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $first->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $first);
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $second);
        // One driver and one guide for the day, however many parties travel.
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '20.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $this->journeyAdmin(), TourGuide::factory()->create(), ['fee_amount' => '40.00']);
        // Itemised, and with no vehicle line: the van and the driver are the
        // one agreed transportation fee above.
        // Each against the budgeted item it answers, so the realised side is
        // comparable with the budget line by line. The boat was not
        // budgeted at all and carries no item: an unplanned cost belongs to
        // this same list rather than to a parallel one.
        $this->recordDepartureExpense($departure->fresh(), 'Site permits', '16000.00', ['item_key' => 'item_permits', 'egp_per_usd' => '50.0000', 'notes' => 'Audit fixtures']);
        $this->recordDepartureExpense($departure->fresh(), 'Meals', '8000.00', ['item_key' => 'item_meals']);
        $this->recordDepartureExpense($departure->fresh(), 'Boat hire', '1000.00');

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertSame(8, $economics->passengerCount);
        $this->assertSame(2, $economics->bookingCount);
        $this->assertSame('1200.00', $economics->revenueUsd);
        $this->assertSame('36000.00', $economics->estimatedCostEgp);
        $this->assertSame('720.00', $economics->estimatedCostUsd());
        $this->assertSame('480.00', $economics->estimatedProfitUsd());
        // Every real-world cost once, all of it in pounds: the two agreed
        // fees (20 + 40) plus the three recorded expenses
        // (16 000 + 8 000 + 1 000). No vehicle expense, because the vehicle
        // is already inside the transportation fee, and no "guide actually
        // paid" column, because that double-counted the guide.
        $this->assertSame('60.00', $economics->obligationsEgp());
        $this->assertFalse($economics->hasUnagreedObligations());
        $this->assertSame('25060.00', $economics->actualCostEgp());
        $this->assertSame('501.20', $economics->actualCostUsd());
        // 1 200 revenue less 501.20 of realised cost.
        $this->assertSame('698.80', $economics->actualProfitUsd());
        $this->assertSame($snapshots, [$first->fresh()->original_price_breakdown, $second->fresh()->original_price_breakdown]);
        $this->assertSame('480.00', $first->operating_cost_usd);
        $this->assertSame('480.00', $second->operating_cost_usd);
        $this->assertSame('600.00', $first->outstandingCustomerAmount());
        $this->assertSame('600.00', $second->outstandingCustomerAmount());
    }

    #[DataProvider('approvedParties')]
    public function test_public_discounted_prices_keep_full_operating_costs_through_collection(string $type, int $adults, int $children, int $young, string $total, string $cost, string $profit): void
    {
        $booking = $this->publicBooking($this->journeyWithMinibus(), $type, $adults, $children, $young);
        $departure = $this->crewAndConfirm($booking);
        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), ['received_by' => CollectionRecipient::Driver]);

        $this->assertSame($total, $booking->original_price_amount);
        $this->assertSame($total, $collection->amount);
        $this->assertSame($cost, $booking->operating_cost_usd);
        $this->assertSame($profit, $booking->original_price_breakdown['profit']);
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
        $this->assertSame($adults + $children + $young, $booking->total_travellers);
    }

    public static function approvedParties(): array
    {
        return [
            'private adult' => ['private', 1, 0, 0, '324.00', '240.00', '84.00'],
            'private child' => ['private', 1, 1, 0, '304.50', '300.00', '4.50'],
            'private free child' => ['private', 1, 0, 1, '203.00', '300.00', '-97.00'],
            'private mixed' => ['private', 1, 1, 1, '243.00', '360.00', '-117.00'],
            'group adults' => ['group', 4, 0, 0, '600.00', '480.00', '120.00'],
            'group half price' => ['group', 3, 1, 0, '525.00', '480.00', '45.00'],
            'group free child loss' => ['group', 3, 0, 1, '450.00', '480.00', '-30.00'],
            'group mixed loss' => ['group', 2, 1, 1, '375.00', '480.00', '-105.00'],
            // $1 325 over twelve is $110.4166…: the unit rounds to
            // $111 at the automatic-pricing limit, giving $1 332 revenue.
            'largest automatically priced group' => ['group', 12, 0, 0, '1332.00', '1060.00', '272.00'],
        ];
    }

    public static function manualInquiryPartySizes(): array
    {
        return [
            'first manual party' => [13],
            'formerly automatic sixteen' => [16],
            'above former limit' => [17],
        ];
    }

    #[DataProvider('manualInquiryPartySizes')]
    public function test_public_parties_above_twelve_are_unpriced_inquiries_without_signed_quotes(int $travelers): void
    {
        $journey = $this->journeyWithMinibus();
        $party = [
            'booking_type' => 'group', 'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => $travelers,
        ];

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $party)
            ->assertOk()
            ->assertJsonPath('data.price_on_request', true)
            ->assertJsonPath('data.total', null)
            ->assertJsonPath('data.quote_token', null);
        $this->assertDatabaseCount('journey_bookings', 0);

        $reference = $this->postJson('/api/public/journey-bookings', [
            ...$party, 'journey_id' => $journey->id, 'full_name' => 'Manual Inquiry Guest',
            'phone_country_code' => '+20', 'phone_number' => '1012345678',
        ])->assertCreated()
            ->assertJsonPath('data.price.price_on_request', true)
            ->assertJsonPath('data.price.calculated_total', null)
            ->json('data.reference');

        $booking = JourneyBooking::query()->where('reference', $reference)->sole();
        $this->assertSame($travelers, $booking->total_travellers);
        $this->assertSame(JourneyBookingStatus::Pending, $booking->status);
        $this->assertNull($booking->original_price_amount);
        $this->assertNull($booking->final_price_amount);
        $this->assertNull($booking->operating_cost_egp);
        $this->assertNull($booking->operating_cost_usd);
        $this->assertNull($booking->markup_percentage_used);
        $this->assertSame('manual_group_pricing', $booking->original_price_breakdown['pricing_pending_reason']);
        $this->assertDatabaseCount('journey_customer_collections', 0);
    }

    public function test_sixteen_person_inquiry_requires_manual_price_and_preserves_its_snapshot_through_collection(): void
    {
        $booking = $this->publicBooking($this->journeyWithMinibus(), 'group', 16);
        $snapshot = $booking->original_price_breakdown;
        $before = $booking->fresh()->getRawOriginal();

        try {
            app(ConfirmJourneyBooking::class)->handle($booking, $this->journeyAdmin());
            $this->fail('An unpriced inquiry must not be confirmed before a price is agreed.');
        } catch (JourneyBookingException $exception) {
            $this->assertSame(__('admin.journey_bookings.error_confirmation_needs_price'), $exception->getMessage());
            $this->assertSame($before, $booking->fresh()->getRawOriginal());
            $this->assertDatabaseCount('journey_customer_collections', 0);
        }

        app(OverrideJourneyBookingPrice::class)->handle($booking, $this->journeyAdmin(), '1600.00', 'Manually agreed group price');
        $departure = $this->crewAndConfirm($booking);
        $this->assertSame('1600.00', $booking->final_price_amount);
        $this->assertSame('1600.00', $booking->outstandingCustomerAmount());

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), ['received_by' => CollectionRecipient::Driver]);

        $this->assertSame('1600.00', $collection->amount);
        $this->assertSame('1600.00', app(DriverLedger::class)->balances($departure->driver)->companyReceivable);
        $this->assertSame('0.00', $booking->refresh()->outstandingCustomerAmount());
        $this->assertSame(16, $booking->total_travellers);
        $this->assertNull($booking->original_price_amount);
        $this->assertNull($booking->operating_cost_usd);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
    }

    public function test_cancelling_a_paid_public_journey_preserves_cash_and_guide_payment_evidence(): void
    {
        $booking = $this->publicBooking($this->publishedJourney(), 'private', 1);
        $departure = $this->crewAndConfirm($booking);
        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), ['received_by' => CollectionRecipient::Driver]);
        app(RecordTourGuidePayment::class)->handle($departure, $this->journeyAdmin());

        app(CancelJourneyBooking::class)->handle($booking, $this->journeyAdmin(), 'Audit cancellation');

        $this->assertSame(JourneyBookingStatus::Cancelled, $booking->status);
        $this->assertSame('324.00', $collection->fresh()->amount);
        $this->assertSame('40.00', $departure->fresh()->tour_guide_paid_egp);
        $this->assertSame('324.00', app(DriverLedger::class)->balances($departure->driver)->companyReceivable);
        $this->assertSame('0.00', app(DriverLedger::class)->balances($departure->driver)->driverPayable);
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
    }

    public function test_processed_booking_snapshot_and_driver_balances_ignore_current_pricing_changes(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'private', 1, 1, 1);
        $departure = $this->crewAndConfirm($booking);
        app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), ['received_by' => CollectionRecipient::Driver]);
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());
        $snapshot = $booking->original_price_breakdown;
        $this->configureExchangeRate('60.0000');
        $journey->forceFill(['private_vehicle_cost_egp' => '20000.00', 'private_markup_percentage' => '75.00'])->save();
        $this->setExpense($journey, self::EXPENSE_GUIDE, '5000.00');

        $booking->refresh();
        $balances = app(DriverLedger::class)->balances($departure->driver);

        $this->assertSame($snapshot, $booking->original_price_breakdown);
        $this->assertSame('243.00', $booking->payablePrice());
        $this->assertSame('360.00', $booking->operating_cost_usd);
        $this->assertSame('50.0000', $booking->egp_per_usd_used);
        $this->assertSame('35.00', $booking->markup_percentage_used);
        $this->assertSame('243.00', $balances->companyReceivable);
        $this->assertSame('0.00', $balances->driverPayable);
        $this->assertSame('20.00', $balances->journeyTransportationPayableEgp);
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
    }

    public function test_stale_collection_is_rejected_after_cancellation(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();
        app(CancelJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin(), 'Cancelled on another page');

        try {
            app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), ['received_by' => CollectionRecipient::Driver]);
            $this->fail('Cancelled booking must not accept a stale collection.');
        } catch (JourneyFinanceException) {
            $this->assertDatabaseCount('journey_customer_collections', 0);
        }
    }

    public function test_completion_freezes_the_driver_agreement_standing_at_that_moment(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->onCrewedDeparture()->create();
        $driver = Driver::factory()->create();
        // Re-agreed before the van went out: completion must use this fee,
        // not the one the departure was first crewed with.
        app(AssignJourneyDriver::class)->handle($booking->departure, $this->journeyAdmin(), $driver, ['fee_amount' => '80.00']);

        $completed = app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $booking->departure->fresh());

        $this->assertSame($driver->id, $completed->completed_driver_id);
        $this->assertSame('80.00', $completed->transportation_fee_earned_egp);
        $this->assertSame('80.00', app(DriverLedger::class)->balances($driver)->journeyTransportationPayableEgp);

        // And it is frozen. Two guards stand in front of it: a completed
        // departure accepts no changes at all, and — should a departure ever
        // hold an earning without being closed — the financial guard refuses
        // on the earning itself. Both are exercised, because the first one
        // masking a missing second one is exactly how a settled amount comes
        // to be rewritten.
        try {
            app(AssignJourneyDriver::class)->handle($completed, $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '5.00']);
            $this->fail('A completed departure must not be re-crewed.');
        } catch (JourneyDepartureException) {
            $this->assertSame('80.00', $completed->fresh()->transportation_fee_earned_egp);
            $this->assertSame($driver->id, $completed->fresh()->completed_driver_id);
        }

        $completed->forceFill(['status' => JourneyDepartureStatus::Confirmed])->save();

        try {
            app(AssignJourneyDriver::class)->handle($completed->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '5.00']);
            $this->fail('A frozen earning must not be reassigned.');
        } catch (JourneyFinanceException) {
            $this->assertSame('80.00', $completed->fresh()->transportation_fee_earned_egp);
            $this->assertSame($driver->id, $completed->fresh()->completed_driver_id);
        }
    }

    /**
     * A confirmed price can be adjusted, and never silently.
     *
     * The suite used to assert the price was frozen at confirmation. That
     * rule is gone, because the only route it left for an ordinary
     * renegotiation was cancel-and-rebook, which destroyed the booking's
     * history to change one figure. What replaces it is not a weaker rule
     * but a different one: every adjustment carries a reason, names its
     * author, enters the trail marked as post-confirmation, and can never
     * fall below the money the customer has already handed over.
     */
    public function test_a_confirmed_price_changes_only_with_a_reason_and_never_below_what_was_paid(): void
    {
        $booking = JourneyBooking::factory()->readyToConfirm()->onCrewedDeparture()->create();
        app(ConfirmJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin());
        $price = $booking->fresh()->final_price_amount;

        // No reason: refused, exactly as before confirmation.
        try {
            app(OverrideJourneyBookingPrice::class)->handle($booking->fresh(), $this->journeyAdmin(), '1.00', '   ');
            $this->fail('A price changed with no reason given.');
        } catch (JourneyBookingException) {
            $this->assertSame($price, $booking->fresh()->final_price_amount);
        }

        app(RecordJourneyCustomerCollection::class)->handle($booking->fresh(), $this->journeyAdmin(), [
            'amount' => '100.00', 'received_by' => CollectionRecipient::Driver,
        ]);

        // Below what the customer has paid: refused, because the booking
        // would owe them a refund nothing here is going to pay.
        try {
            app(OverrideJourneyBookingPrice::class)->handle($booking->fresh(), $this->journeyAdmin(), '1.00', 'Stale page');
            $this->fail('A booking was priced below what the customer had paid.');
        } catch (JourneyBookingException) {
            $this->assertSame($price, $booking->fresh()->final_price_amount);
        }

        // With a reason, and above the money collected: recorded.
        $adjusted = app(OverrideJourneyBookingPrice::class)
            ->handle($booking->fresh(), $this->journeyAdmin(), '200.00', 'Two travellers withdrew.');

        $this->assertSame('200.00', $adjusted->final_price_amount);
        $this->assertSame('Two travellers withdrew.', $adjusted->price_override_reason);
        $this->assertSame('100.00', $adjusted->outstandingCustomerAmount());
        $this->assertDatabaseHas('activity_log', [
            'description' => 'journey_booking.price_overridden',
            'subject_id' => $booking->getKey(),
        ]);
    }

    public function test_a_performed_journeys_price_is_locked_for_good(): void
    {
        $booking = JourneyBooking::factory()->completed()->onCompletedDeparture()->create();
        $price = $booking->final_price_amount;

        try {
            app(OverrideJourneyBookingPrice::class)->handle($booking->fresh(), $this->journeyAdmin(), '1.00', 'Stale page');
            $this->fail('A completed journey was repriced.');
        } catch (JourneyBookingException) {
            // Expected: the figure the driver was accountable for is history.
            $this->assertSame($price, $booking->fresh()->final_price_amount);
        }
    }

    public function test_stale_confirmation_cannot_resurrect_cancelled_booking(): void
    {
        $booking = JourneyBooking::factory()->readyToConfirm()->create();
        app(CancelJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin(), 'Cancelled elsewhere');

        try {
            app(ConfirmJourneyBooking::class)->handle($booking, $this->journeyAdmin());
            $this->fail('Cancelled booking must stay cancelled.');
        } catch (JourneyBookingException) {
            $this->assertSame(JourneyBookingStatus::Cancelled, $booking->fresh()->status);
        }
    }

    public function test_stale_driver_assignment_cannot_change_a_completed_departure(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->onCrewedDeparture()->create();
        $departure = app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $booking->departure->fresh());
        $driverId = $departure->driver_id;

        try {
            app(AssignJourneyDriver::class)->handle($departure, $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '80.00']);
            $this->fail('Completed agreement must remain locked.');
        } catch (JourneyDepartureException) {
            $this->assertSame($driverId, $departure->fresh()->driver_id);
            $this->assertSame('20.00', $departure->fresh()->transportation_fee_earned_egp);
        }
    }

    public function test_stale_guide_assignment_cannot_replace_a_paid_guide(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->onCrewedDeparture()->create();
        $departure = $booking->departure;
        app(RecordTourGuidePayment::class)->handle($departure->fresh(), $this->journeyAdmin());
        $guideId = $departure->tour_guide_id;

        try {
            app(AssignTourGuide::class)->handle($departure->fresh(), $this->journeyAdmin(), TourGuide::factory()->create(), ['fee_amount' => '90.00']);
            $this->fail('Paid guide agreement must remain locked.');
        } catch (JourneyFinanceException) {
            $this->assertSame($guideId, $departure->fresh()->tour_guide_id);
            $this->assertSame('40.00', $departure->fresh()->tour_guide_paid_egp);
        }
    }

    public function test_stale_guide_payment_is_rejected_on_a_cancelled_departure(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->onCrewedDeparture()->create();
        $departure = $booking->departure;
        $departure->forceFill(['status' => JourneyDepartureStatus::Cancelled])->save();

        try {
            app(RecordTourGuidePayment::class)->handle($departure->fresh(), $this->journeyAdmin());
            $this->fail('A cancelled departure must not accept a guide payment.');
        } catch (JourneyFinanceException) {
            $this->assertNull($departure->fresh()->tour_guide_paid_at);
        }
    }

    public function test_failed_collection_audit_log_rolls_back_the_financial_entry(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->onCrewedDeparture()->create();
        $activityClass = config('activitylog.activity_model');
        $activityClass::creating(static function (): void {
            throw new RuntimeException('Simulated audit storage failure');
        });

        try {
            app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), ['received_by' => CollectionRecipient::Driver]);
            $this->fail('Audit storage failure must escape.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated audit storage failure', $exception->getMessage());
            $this->assertDatabaseCount('journey_customer_collections', 0);
        } finally {
            $activityClass::flushEventListeners();
        }
    }

    public function test_departure_removal_rechecks_closed_status_and_preserves_assignment(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'group', 4);
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $booking->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
        $booking->refresh();
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '20.00']);
        // Confirmed first: the operation closes the customer agreements it
        // performed, and a party nobody has agreed a price with is not one.
        app(ConfirmJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin());
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());

        try {
            app(RemoveBookingFromDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
            $this->fail('A closed departure must retain its assignments.');
        } catch (JourneyDepartureException) {
            $this->assertSame($departure->id, $booking->fresh()->journey_departure_id);
        }
    }

    public function test_a_departure_cannot_be_declared_performed_by_a_plain_status_change(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'group', 4);
        $departure = $this->crewAndConfirm($booking);

        try {
            app(UpdateJourneyDeparture::class)->setStatus($this->journeyAdmin(), $departure->fresh(), JourneyDepartureStatus::Completed);
            $this->fail('A status change marked a departure as performed.');
        } catch (JourneyDepartureException) {
            // The earning has to be frozen by the completing action, so that
            // is the only way in. A status change here would leave a day's
            // work performed with nothing owed to the driver who did it.
            $this->assertNotSame(JourneyDepartureStatus::Completed, $departure->fresh()->status);
            $this->assertNull($departure->fresh()->transportation_fee_earned_egp);
        }

        $completed = app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());

        $this->assertSame(JourneyDepartureStatus::Completed, $completed->status);
        $this->assertSame('20.00', $completed->transportation_fee_earned_egp);
    }

    public function test_departure_removal_records_the_explicit_authorized_admin_without_a_session(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'group', 4);
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $booking->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);

        app(RemoveBookingFromDeparture::class)->handle($this->journeyAdmin(), $departure, $booking->fresh());

        $this->assertNull($booking->fresh()->journey_departure_id);
        $this->assertSame($this->journeyAdmin()->id, $departure->fresh()->updated_by_admin_id);
    }

    public function test_recorded_actual_usd_profit_survives_exchange_rate_change(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'group', 4);
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $booking->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '20.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $this->journeyAdmin(), TourGuide::factory()->create(), ['fee_amount' => '40.00']);
        $this->recordDepartureExpense($departure->fresh(), 'Site permits', '8000.00', ['item_key' => 'item_permits', 'egp_per_usd' => '50.0000']);
        $this->recordDepartureExpense($departure->fresh(), 'Meals', '4000.00', ['item_key' => 'item_meals']);
        $before = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->configureExchangeRate('60.0000');

        $after = app(JourneyDepartureCosting::class)->for($departure->fresh());

        // 12 000 EGP of recorded expenses plus the 60 EGP of agreed fees,
        // reported at the rate fixed on the departure when the expenses were
        // recorded — not at the rate configured today.
        $this->assertSame('241.20', $before->actualCostUsd());
        $this->assertSame('358.80', $before->actualProfitUsd());
        $this->assertSame('241.20', $after->actualCostUsd());
        $this->assertSame('358.80', $after->actualProfitUsd());
        $this->assertSame('12060.00', $after->actualCostEgp());
        $this->assertSame('480.00', $booking->fresh()->operating_cost_usd);
    }

    #[DataProvider('invalidQuoteTokens')]
    public function test_public_booking_rejects_expired_tampered_or_future_quotes(string $failure): void
    {
        $journey = $this->publishedJourney();
        $party = ['booking_type' => 'private', 'travel_date' => now()->addDays(14)->toDateString(), 'adults_count' => 1];
        $token = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $party)->assertOk()->json('data.quote_token');

        if ($failure === 'expired') {
            $this->travel((int) config('journeys.quote_ttl_minutes') + 1)->minutes();
        } elseif ($failure === 'future') {
            $this->travel(-2)->minutes();
        } else {
            $token = 'tampered-'.$token;
        }

        $this->postJson('/api/public/journey-bookings', [
            ...$party, 'journey_id' => $journey->id, 'full_name' => 'Invalid Quote Guest',
            'phone_country_code' => '+20', 'phone_number' => '1012345678', 'quote_token' => $token,
        ])->assertConflict();

        $this->assertDatabaseCount('journey_bookings', 0);
    }

    public static function invalidQuoteTokens(): array
    {
        return ['expired' => ['expired'], 'tampered' => ['tampered'], 'future' => ['future']];
    }

    private function publicBooking(Journey $journey, string $type, int $adults, int $children = 0, int $young = 0): JourneyBooking
    {
        $party = ['booking_type' => $type, 'travel_date' => now()->addDays(14)->toDateString(), 'adults_count' => $adults, 'children_count' => $children, 'young_children_count' => $young];
        $token = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $party)->assertOk()->json('data.quote_token');
        $reference = $this->postJson('/api/public/journey-bookings', [
            ...$party, 'journey_id' => $journey->id, 'full_name' => 'Financial Audit Guest',
            'phone_country_code' => '+20', 'phone_number' => '1012345678', 'quote_token' => $token,
        ])->assertCreated()->json('data.reference');

        return JourneyBooking::query()->where('reference', $reference)->sole();
    }

    /**
     * Arrange the operation this booking travels on, then confirm the
     * booking.
     *
     * The driver and the guide are the DEPARTURE's, each with one fixed fee
     * for the day. The returned departure is what the financial assertions
     * read, because that is where the obligations now live.
     */
    private function crewAndConfirm(JourneyBooking $booking): JourneyDeparture
    {
        $admin = $this->journeyAdmin();
        $departure = app(CreateJourneyDeparture::class)->handle(
            $admin,
            $booking->journey,
            $booking->travel_date->toDateString(),
        );
        app(AssignJourneyDriver::class)->handle($departure, $admin, Driver::factory()->create(), ['fee_amount' => '20.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $admin, TourGuide::factory()->create(), ['fee_amount' => '40.00']);
        app(AssignBookingToDeparture::class)->handle($admin, $departure->fresh(), $booking);
        app(ConfirmJourneyBooking::class)->handle($booking, $admin);

        return $departure->fresh();
    }
}
