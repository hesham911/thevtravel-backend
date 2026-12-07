<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\RecordDepartureExpense;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTransportationFeePayment;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Journeys\CustomerCollectionStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Transportation\DriverLedger;
use App\Support\Pricing\Egp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The operational money of a journey: who is holding the customer's dollars,
 * what the company owes in pounds, and when either of those is settled.
 *
 * Two currencies, two separate obligations, and no arithmetic between them.
 * The customer's agreement is in USD. The driver's and guide's agreements
 * are in EGP. The driver may be holding the customer's dollars while the
 * company still owes them pounds, and the business settles those as two
 * separate acts — so the software reports them as two figures and never
 * nets one against the other.
 */
class JourneyOperationalFinanceTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        $this->configureExchangeRate('50.0000');
    }

    // ── Who received the money ───────────────────────────────────────────

    public function test_money_paid_into_the_office_creates_no_driver_debt(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture(driver: $driver)
            ->create(['final_price_amount' => '8000.00']);

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, [
            'amount' => '8000.00',
            'received_by' => CollectionRecipient::Company,
        ]);

        $this->assertSame(CollectionRecipient::Company, $collection->received_by);
        // No driver is named, because none was handed anything.
        $this->assertNull($collection->driver_id);
        $this->assertFalse($collection->isHeldByDriver());
        // The booking is paid; the driver owes the company nothing for it.
        $this->assertTrue($booking->fresh()->isCustomerCollected());
        $this->assertSame('0.00', app(DriverLedger::class)->balances($driver)->companyReceivable);
    }

    public function test_the_company_can_be_paid_before_any_driver_exists(): void
    {
        $admin = $this->journeyAdmin();
        // No departure, no driver: a deposit taken when the booking is made.
        $booking = JourneyBooking::factory()->confirmed()->create([
            'original_price_amount' => '8000.00',
            'final_price_amount' => '8000.00',
        ]);

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, [
            'amount' => '2000.00',
            'received_by' => CollectionRecipient::Company,
        ]);

        $this->assertSame('2000.00', $collection->amount);
        $this->assertNull($booking->fresh()->journey_departure_id);
        $this->assertSame(CustomerCollectionStatus::PartiallyPaid, $booking->fresh()->collectionStatus());
        $this->assertSame('6000.00', $booking->fresh()->outstandingCustomerAmount());
    }

    public function test_a_driver_receipt_keeps_the_person_who_actually_took_the_cash(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $other = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture(driver: $driver)
            ->create(['final_price_amount' => '8000.00']);

        app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, [
            'received_by' => CollectionRecipient::Driver,
        ]);

        // Reassigning the operation afterwards cannot move the cash to
        // somebody who never held it.
        $booking->departure->forceFill(['driver_id' => $other->getKey()])->save();

        $this->assertSame('8000.00', app(DriverLedger::class)->balances($driver->fresh())->companyReceivable);
        $this->assertSame('0.00', app(DriverLedger::class)->balances($other->fresh())->companyReceivable);
    }

    public function test_a_mix_of_office_and_driver_payments_bills_only_what_the_driver_took(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture(driver: $driver)
            ->create(['final_price_amount' => '8000.00']);

        // The deposit by transfer, the balance in cash on the morning.
        app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, [
            'amount' => '3000.00', 'received_by' => CollectionRecipient::Company,
        ]);
        app(RecordJourneyCustomerCollection::class)->handle($booking->fresh(), $admin, [
            'amount' => '5000.00', 'received_by' => CollectionRecipient::Driver,
        ]);

        $this->assertSame('8000.00', $booking->fresh()->collectedAmount());
        $this->assertSame(CustomerCollectionStatus::FullyPaid, $booking->fresh()->collectionStatus());
        // Only the 5 000 the driver was handed.
        $this->assertSame('5000.00', app(DriverLedger::class)->balances($driver->fresh())->companyReceivable);
    }

    public function test_the_same_payment_submitted_twice_is_recorded_once(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()->create([
            'original_price_amount' => '8000.00', 'final_price_amount' => '8000.00',
        ]);
        $data = ['amount' => '1000.00', 'idempotency_key' => 'the-same-form-twice'];

        $first = app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, $data);
        $second = app(RecordJourneyCustomerCollection::class)->handle($booking->fresh(), $admin, $data);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, JourneyCustomerCollection::query()->count());
        $this->assertSame('7000.00', $booking->fresh()->outstandingCustomerAmount());
    }

    // ── One action closes the operation ──────────────────────────────────

    public function test_one_action_completes_the_departure_and_every_booking_that_travelled(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->crewed('1000.00', '2000.00')->create();
        $travelling = JourneyBooking::factory()->count(2)->for($journey)->confirmed()->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
            'booking_type' => 'group',
            'final_price_amount' => '600.00',
        ]);
        $cancelled = JourneyBooking::factory()->for($journey)->cancelled()->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
            'booking_type' => 'group',
        ]);

        $completed = app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());

        $this->assertSame(JourneyDepartureStatus::Completed, $completed->status);
        foreach ($travelling as $booking) {
            $this->assertSame(JourneyBookingStatus::Completed, $booking->fresh()->status);
            $this->assertNotNull($booking->fresh()->completed_at);
        }
        // A cancelled booking stays cancelled: it did not travel.
        $this->assertSame(JourneyBookingStatus::Cancelled, $cancelled->fresh()->status);
        // ONE earning for the morning, however many parties were on board.
        $this->assertSame('1000.00', $completed->transportation_fee_earned_egp);
    }

    public function test_a_refusal_leaves_neither_the_departure_nor_its_bookings_half_closed(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        // Crewed but with no agreed fee: the completion is refused.
        $departure = JourneyDeparture::factory()->for($journey)->crewed()->create();
        $departure->forceFill(['agreed_transportation_fee_egp' => null])->save();
        $booking = JourneyBooking::factory()->for($journey)->confirmed()->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
            'booking_type' => 'group',
            'final_price_amount' => '600.00',
        ]);

        try {
            app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());
            $this->fail('An operation with no agreed fee was closed.');
        } catch (JourneyFinanceException) {
            // Expected: nobody agreed what the driver is owed.
        }

        $this->assertNotSame(JourneyDepartureStatus::Completed, $departure->fresh()->status);
        $this->assertSame(JourneyBookingStatus::Confirmed, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->completed_at);
        $this->assertNull($departure->fresh()->transportation_fee_earned_egp);
    }

    public function test_completion_does_not_require_the_customer_to_have_paid(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture()
            ->create(['final_price_amount' => '8000.00']);

        $completed = app(CompleteJourneyDeparture::class)->handle($admin, $booking->departure->fresh());

        // The van went out. That is an operational fact, and refusing to
        // record it until the books balance would mean refusing to record
        // what actually happened.
        $this->assertSame(JourneyDepartureStatus::Completed, $completed->status);
        $this->assertSame('8000.00', $booking->fresh()->outstandingCustomerAmount());
        $this->assertFalse($completed->isTransportationFeePaid());
    }

    // ── The frozen estimate ─────────────────────────────────────────────

    public function test_completion_freezes_the_budget_the_result_is_measured_against(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->crewed('1000.00', '2000.00')->create();
        JourneyBooking::factory()->for($journey)->confirmed()->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
            'booking_type' => 'group',
            'adults_count' => 4,
            'final_price_amount' => '600.00',
        ]);

        $estimateBefore = app(JourneyDepartureCosting::class)->for($departure->fresh())->estimatedCostEgp;
        $completed = app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());

        $this->assertNotNull($completed->estimate_frozen_at);
        $snapshot = $completed->frozenEstimate();
        $this->assertSame($estimateBefore, $snapshot['total_egp']);
        $this->assertNotEmpty($snapshot['lines']);

        // Reconfiguring the journey afterwards rewrites nothing historical.
        $journey->forceFill(['microbus_cost_egp' => '90000.00', 'minibus_cost_egp' => '90000.00'])->save();
        $this->configureExchangeRate('70.0000');

        $after = app(JourneyDepartureCosting::class)->for($completed->fresh());
        $this->assertTrue($after->estimateIsFrozen);
        $this->assertSame($estimateBefore, $after->estimatedCostEgp);
    }

    // ── Settling the pounds ─────────────────────────────────────────────

    public function test_the_transportation_fee_is_payable_after_completion_without_reopening_it(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture(transportationFee: '9000.00', driver: $driver)
            ->create(['final_price_amount' => '600.00']);
        $completed = app(CompleteJourneyDeparture::class)->handle($admin, $booking->departure->fresh());

        $this->assertSame('9000.00', app(DriverLedger::class)->balances($driver->fresh())->journeyTransportationPayableEgp);

        $paid = app(RecordTransportationFeePayment::class)->handle($completed->fresh(), $admin, [
            'reference' => 'Cash, 6 December',
        ]);

        // Paid in full, and the operation stays closed throughout.
        $this->assertSame('9000.00', $paid->transportation_fee_paid_egp);
        $this->assertNotNull($paid->transportation_fee_paid_at);
        $this->assertSame(JourneyDepartureStatus::Completed, $paid->status);
        $this->assertTrue($paid->isTransportationFeePaid());
        $this->assertSame('0.00', app(DriverLedger::class)->balances($driver->fresh())->journeyTransportationPayableEgp);

        // And not twice for one morning's work.
        $this->expectException(JourneyFinanceException::class);
        app(RecordTransportationFeePayment::class)->handle($paid->fresh(), $admin);
    }

    public function test_the_two_currencies_are_reported_side_by_side_and_never_netted(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture(transportationFee: '9000.00', driver: $driver)
            ->create(['final_price_amount' => '600.00']);
        app(CompleteJourneyDeparture::class)->handle($admin, $booking->departure->fresh());
        app(RecordJourneyCustomerCollection::class)->handle($booking->fresh(), $admin, [
            'received_by' => CollectionRecipient::Driver,
        ]);

        $balances = app(DriverLedger::class)->balances($driver->fresh());

        // The driver is holding 600 dollars of the company's money and is
        // owed 9 000 pounds for driving. At the configured rate those happen
        // to be about the same size, and they are still not offset: no such
        // exchange was ever agreed between the parties.
        $this->assertSame('600.00', $balances->companyReceivable);
        $this->assertSame('9000.00', $balances->journeyTransportationPayableEgp);
        $this->assertSame('0.00', $balances->driverPayable);
        // The net settlement is the USD position only.
        $this->assertSame('600.00', $balances->netSettlement());
        $this->assertTrue($balances->owesJourneyTransportationEgp());
        $this->assertFalse($balances->isFullySettled());
    }

    // ── What is known, and what is merely zero ──────────────────────────

    public function test_an_itemised_expense_is_charged_once_and_an_unknown_one_is_not_a_zero(): void
    {
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->crewed('1000.00', '2000.00')->create();
        JourneyBooking::factory()->for($journey)->confirmed()->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
            'booking_type' => 'group',
            'final_price_amount' => '600.00',
        ]);

        $this->recordDepartureExpense($departure->fresh(), 'Site permits', '4000.00', ['item_key' => 'item_permits']);
        $this->recordDepartureExpense($departure->fresh(), 'Boat hire', null);
        // The journey's remaining budgeted expenses answered, so the only
        // thing left unresolved is the boat nobody has priced.
        $this->confirmNothingFurtherWasIncurred($departure);

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertTrue($economics->hasUnresolvedExpenses);
        $this->assertNull($economics->actualCostEgp());

        // Answered as "it never happened", which is a different fact from
        // "nobody knows" and completes the total.
        $boat = $departure->fresh()->expenses()->where('label', 'Boat hire')->sole();
        app(RecordDepartureExpense::class)->handle(
            $departure->fresh(),
            $this->journeyAdmin(),
            ['status' => ActualExpenseStatus::NotIncurred, 'amount_egp' => null],
            $boat,
        );

        $settled = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertFalse($settled->hasUnresolvedExpenses);
        $this->assertSame('4000.00', $departure->fresh()->actualExpensesEgp());
        $this->assertSame(Egp::add('3000.00', '4000.00'), $settled->actualCostEgp());
    }
}
