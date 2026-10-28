<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CompleteJourneyBooking;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Transportation\RecordCustomerCollection;
use App\Actions\Transportation\RecordDriverCashHandover;
use App\Enums\Journeys\DriverCompensationType;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Models\TourGuide;
use App\Models\TransportationBooking;
use App\Models\TransportationSetting;
use App\Services\Transportation\DriverLedger;
use App\Services\Transportation\DriverStatementBuilder;
use App\Support\Transportation\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The money on a journey booking, and how it reaches the one driver ledger
 * the company already keeps.
 *
 * The questions these tests exist to answer are the ones that go wrong
 * quietly: is a guide paid twice, is a journey's cash counted twice, and
 * does adding journeys to a driver's account change what their transfers
 * were already saying.
 */
class JourneyBookingFinanceTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    // ── Tour guide payment ─────────────────────────────────────────────

    public function test_the_guide_is_paid_once_in_full_and_never_by_confirming(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()->create(['tour_guide_fee_amount' => '600.00']);

        // Confirmation left the payment alone.
        $this->assertFalse($booking->isTourGuidePaid());

        $paid = app(RecordTourGuidePayment::class)->handle($booking, $admin, [
            'reference' => 'TRF-2026-114',
        ]);

        $this->assertTrue($paid->isTourGuidePaid());
        $this->assertSame('600.00', $paid->tour_guide_paid_amount);
        $this->assertSame($admin->getKey(), $paid->tour_guide_paid_by_admin_id);
        $this->assertSame('TRF-2026-114', $paid->tour_guide_payment_reference);

        // A second payment is refused rather than recorded.
        $this->expectException(JourneyFinanceException::class);
        app(RecordTourGuidePayment::class)->handle($paid, $admin, []);
    }

    public function test_a_guide_payment_that_is_not_the_agreed_fee_is_refused(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create(['tour_guide_fee_amount' => '600.00']);

        $this->expectException(JourneyFinanceException::class);

        app(RecordTourGuidePayment::class)->handle($booking, $this->journeyAdmin(), ['amount' => '500.00']);
    }

    public function test_the_agreed_fee_cannot_be_changed_after_the_guide_has_been_paid(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()->create(['tour_guide_fee_amount' => '600.00']);
        app(RecordTourGuidePayment::class)->handle($booking, $admin, []);

        $this->expectException(JourneyFinanceException::class);

        app(AssignTourGuide::class)->handle(
            $booking->refresh(),
            $admin,
            TourGuide::factory()->create(),
            ['fee_amount' => '900.00'],
        );
    }

    public function test_the_agreed_cost_and_the_payment_are_not_counted_as_two_expenses(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()->create([
            'final_price_amount' => '8000.00',
            'tour_guide_fee_amount' => '600.00',
            'driver_compensation_type' => DriverCompensationType::Fixed,
            'driver_compensation_amount' => '400.00',
        ]);

        $marginBefore = $booking->expectedGrossMargin();
        app(RecordTourGuidePayment::class)->handle($booking, $admin, []);

        // Paying the guide settles the obligation the margin already
        // counted; it does not subtract the cost a second time.
        $this->assertSame('7000.00', $marginBefore);
        $this->assertSame('7000.00', $booking->refresh()->expectedGrossMargin());
    }

    // ── Customer cash collection ───────────────────────────────────────

    public function test_a_collection_is_the_only_evidence_that_a_customer_paid(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->completed()->create([
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
        ]);

        // Completed, and still not collected: the two are separate facts.
        $this->assertFalse($booking->isCustomerCollected());
        $this->assertSame('8000.00', $booking->outstandingCustomerAmount());

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $admin);

        $this->assertSame('8000.00', $collection->amount);
        $this->assertSame($driver->getKey(), $collection->driver_id);
        $this->assertTrue($booking->refresh()->isCustomerCollected());
        $this->assertSame('0.00', $booking->refresh()->outstandingCustomerAmount());
    }

    public function test_a_second_collection_on_the_same_booking_is_refused(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->completed()->create(['final_price_amount' => '8000.00']);

        app(RecordJourneyCustomerCollection::class)->handle($booking, $admin);

        $this->expectException(JourneyFinanceException::class);
        app(RecordJourneyCustomerCollection::class)->handle($booking->refresh(), $admin);
    }

    public function test_a_collection_keeps_the_driver_who_actually_held_the_cash(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $other = Driver::factory()->create();
        $booking = JourneyBooking::factory()->completed()->create([
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
        ]);

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $admin);
        $booking->forceFill(['driver_id' => $other->getKey()])->save();

        $this->assertSame($driver->getKey(), $collection->fresh()->driver_id);
    }

    public function test_a_collection_on_a_cancelled_booking_is_refused(): void
    {
        $booking = JourneyBooking::factory()->cancelled()->create(['final_price_amount' => '8000.00']);

        $this->expectException(JourneyFinanceException::class);

        app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());
    }

    public function test_paying_the_guide_moves_nothing_in_the_drivers_account(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->completed()->create([
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
            'driver_compensation_earned_amount' => '400.00',
            'tour_guide_fee_amount' => '600.00',
        ]);
        app(RecordJourneyCustomerCollection::class)->handle($booking, $admin);

        $before = app(DriverLedger::class)->balances($driver->refresh());

        app(RecordTourGuidePayment::class)->handle($booking->refresh(), $admin, []);

        $after = app(DriverLedger::class)->balances($driver->refresh());

        // The guide is paid by the company out of its own account. The
        // driver is holding the customer's cash either way, and is owed
        // their own compensation either way: neither figure moves.
        $this->assertSame($before->companyReceivable, $after->companyReceivable);
        $this->assertSame($before->driverPayable, $after->driverPayable);
        $this->assertSame('8000.00', $after->companyReceivable);
        $this->assertSame('400.00', $after->driverPayable);
    }

    public function test_journey_compensation_ignores_the_transportation_commission_rate(): void
    {
        $admin = $this->journeyAdmin();
        // A global rate that would give a very different answer if anything
        // reached for it.
        TransportationSetting::current()->forceFill(['driver_commission_percentage' => '20.00'])->save();

        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()->create([
            'driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
        ]);

        // Agreed per journey: a flat fee that is nothing like 20% of 8 000.
        app(AssignJourneyDriver::class)->handle($booking, $admin, $driver, [
            'compensation_type' => DriverCompensationType::Fixed->value,
            'amount' => '400.00',
        ]);
        $completed = app(CompleteJourneyBooking::class)->handle($booking->refresh(), $admin);

        $this->assertSame('400.00', $completed->driver_compensation_earned_amount);
        $this->assertSame('400.00', app(DriverLedger::class)->journeyEarnedCompensationTotal($driver));

        // And a percentage agreement uses its own rate, not the global one.
        $second = JourneyBooking::factory()->confirmed()->create([
            'driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
        ]);
        app(AssignJourneyDriver::class)->handle($second, $admin, $driver, [
            'compensation_type' => DriverCompensationType::Percentage->value,
            'percentage' => '12.50',
        ]);
        $completedSecond = app(CompleteJourneyBooking::class)->handle($second->refresh(), $admin);

        $this->assertSame('1000.00', $completedSecond->driver_compensation_earned_amount);
    }

    // ── The unified driver ledger ──────────────────────────────────────

    public function test_a_driver_has_one_account_covering_transfers_and_journeys(): void
    {
        $admin = $this->journeyAdmin([
            'journey_finance.record_collection',
            'transportation_collections.create',
            'driver_settlements.handover',
            'transportation_bookings.view',
        ]);
        $driver = Driver::factory()->create();

        // A transfer: $100 collected, $20 commission earned.
        $transfer = TransportationBooking::factory()->create([
            'status' => TransportationBookingStatus::Completed,
            'confirmed_price_usd' => '100.00',
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'driver_commission_percentage' => '20.00',
            'driver_commission_amount_usd' => '20.00',
            'completed_at' => now()->subDays(2),
        ]);
        app(RecordCustomerCollection::class)->handle($transfer, $admin);

        // A journey: $8000 collected, $400 compensation earned.
        $journeyBooking = JourneyBooking::factory()->completed()->create([
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
            'driver_compensation_earned_amount' => '400.00',
            'completed_at' => now()->subDay(),
        ]);
        app(RecordJourneyCustomerCollection::class)->handle($journeyBooking, $admin);

        $balances = app(DriverLedger::class)->balances($driver);

        // One receivable and one payable, each counting both sources once.
        $this->assertSame('8100.00', $balances->companyReceivable);
        $this->assertSame('420.00', $balances->driverPayable);
        $this->assertSame('7680.00', $balances->netSettlement());
    }

    public function test_one_handover_settles_cash_from_either_kind_of_work(): void
    {
        $admin = $this->journeyAdmin([
            'journey_finance.record_collection',
            'driver_settlements.handover',
        ]);
        $driver = Driver::factory()->create();

        $booking = JourneyBooking::factory()->completed()->create([
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
        ]);
        app(RecordJourneyCustomerCollection::class)->handle($booking, $admin);

        app(RecordDriverCashHandover::class)->handle($driver, $admin, ['amount_usd' => '5000.00']);

        $balances = app(DriverLedger::class)->balances($driver);

        // The handover reduces what the driver is holding — once.
        $this->assertSame('3000.00', $balances->companyReceivable);
    }

    public function test_the_monthly_statement_breaks_the_two_sources_out_without_double_counting(): void
    {
        $admin = $this->journeyAdmin([
            'journey_finance.record_collection',
            'transportation_collections.create',
            'transportation_bookings.view',
        ]);
        $driver = Driver::factory()->create();

        $transfer = TransportationBooking::factory()->create([
            'status' => TransportationBookingStatus::Completed,
            'confirmed_price_usd' => '100.00',
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'driver_commission_amount_usd' => '20.00',
            'completed_at' => now()->subDays(2),
        ]);
        app(RecordCustomerCollection::class)->handle($transfer, $admin);

        $journeyBooking = JourneyBooking::factory()->completed()->create([
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
            'driver_compensation_earned_amount' => '400.00',
            'completed_at' => now()->subDay(),
        ]);
        app(RecordJourneyCustomerCollection::class)->handle($journeyBooking, $admin);

        $statement = app(DriverStatementBuilder::class)
            ->build($driver, (int) now()->format('Y'), (int) now()->format('n'));

        $this->assertSame('20.00', $statement->transportationEarnedCommissions());
        $this->assertSame('400.00', $statement->journeyEarnedCompensation());
        $this->assertSame('420.00', $statement->earnedCommissions());

        $this->assertSame('100.00', $statement->transportationCollectionsTotal());
        $this->assertSame('8000.00', $statement->journeyCollectionsTotal());
        $this->assertSame('8100.00', $statement->collectionsTotal());

        $this->assertCount(1, $statement->journeyLines());
        $this->assertCount(1, $statement->tripLines());
        // The month's own movements still explain the closing balances.
        $this->assertTrue($statement->reconciles());
    }

    public function test_every_journey_amount_is_recorded_in_the_one_currency_the_ledger_sums(): void
    {
        $admin = $this->journeyAdmin();
        $journey = $this->publishedJourney('3200.00');

        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(10)->toDateString(),
            'adults_count' => 1,
        ], $admin);

        // The business books, collects and settles in one currency, so a
        // booking records it rather than choosing it — and the collection
        // beside it says the same thing.
        $this->assertSame(Money::CURRENCY, $booking->currency);
        $this->assertSame(Money::CURRENCY, $booking->original_price_breakdown['currency']);

        $booking->forceFill([
            'status' => JourneyBookingStatus::Completed,
            'final_price_amount' => '3200.00',
            'driver_id' => Driver::factory()->create()->getKey(),
            'completed_at' => now(),
        ])->save();
        $booking->forceFill(['completed_driver_id' => $booking->driver_id])->save();

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking->refresh(), $admin);

        $this->assertSame(Money::CURRENCY, $collection->currency);
    }

    public function test_adding_journeys_does_not_change_an_existing_transfer_statement(): void
    {
        $admin = $this->journeyAdmin([
            'transportation_collections.create',
            'transportation_bookings.view',
        ]);
        $driver = Driver::factory()->create();

        $transfer = TransportationBooking::factory()->create([
            'status' => TransportationBookingStatus::Completed,
            'confirmed_price_usd' => '100.00',
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'driver_commission_amount_usd' => '20.00',
            'completed_at' => now()->subDays(2),
        ]);
        app(RecordCustomerCollection::class)->handle($transfer, $admin);

        $before = app(DriverLedger::class)->balances($driver);

        // A journey belonging to a DIFFERENT driver must not touch this one.
        JourneyBooking::factory()->completed()->create([
            'final_price_amount' => '8000.00',
            'driver_compensation_earned_amount' => '400.00',
        ]);

        $after = app(DriverLedger::class)->balances($driver);

        $this->assertSame($before->companyReceivable, $after->companyReceivable);
        $this->assertSame($before->driverPayable, $after->driverPayable);
        $this->assertSame('100.00', $after->companyReceivable);
        $this->assertSame('20.00', $after->driverPayable);
    }

    public function test_recording_a_collection_needs_the_financial_permission(): void
    {
        $booking = JourneyBooking::factory()->completed()->create(['final_price_amount' => '8000.00']);
        $viewer = $this->adminWith('journey_bookings.view');

        $this->expectException(JourneyFinanceException::class);

        app(RecordJourneyCustomerCollection::class)->handle($booking, $viewer);
    }

    public function test_a_journey_collection_is_immutable_once_posted(): void
    {
        $collection = JourneyCustomerCollection::factory()->create();
        $admin = $this->journeyAdmin();

        $this->assertFalse($admin->can('update', $collection));
        $this->assertFalse($admin->can('delete', $collection));
    }
}
