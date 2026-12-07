<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\RecordTransportationFeePayment;
use App\Actions\Transportation\RecordDriverCashHandover;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Transportation\DriverLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Settling the money after the van has come back.
 *
 * Completion is an operational fact, not a settlement: the driver has earned
 * the fee and has not been paid it, the guide is owed theirs, the family may
 * still owe the balance, and the actual costs are known only afterwards. So
 * every one of those must still be recordable against a COMPLETED
 * departure, and none of them may reopen it.
 *
 * The usability audit reported a completed departure as having no financial
 * actions at all. That was the missing-permission defect, not a rule — the
 * two finance permissions those actions are guarded by existed in no
 * database, so they rendered for nobody. These tests pin the rule itself, so
 * a future change that made completion a settlement gate would fail here
 * rather than be discovered on a screen.
 */
class CompletedDepartureSettlementTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    /** A completed operation with a driver, a guide, and a part-paid family. */
    private function completedOperation(): JourneyDeparture
    {
        $journey = $this->publishedJourney();
        $date = today()->subDays(2)->toDateString();

        $departure = JourneyDeparture::factory()->for($journey)->create([
            'driver_id' => Driver::factory()->create()->id,
            'agreed_transportation_fee_egp' => '4000.00',
            'departure_date' => $date,
        ]);

        JourneyBooking::factory()->for($journey)->confirmed()
            ->travellingOn($date)
            ->create(['journey_departure_id' => $departure->id]);

        app(AssignTourGuide::class)->handle(
            $departure->fresh(),
            $this->journeyAdmin(),
            TourGuide::factory()->create(),
            ['fee_amount' => '1500.00'],
        );

        return $this->completeDeparture($departure->fresh());
    }

    public function test_the_operation_is_completed_before_any_of_this(): void
    {
        $this->seedPermissions();
        $departure = $this->completedOperation();

        $this->assertSame(JourneyDepartureStatus::Completed, $departure->status);
        $this->assertSame(JourneyBookingStatus::Completed, $departure->bookings->first()->status);
    }

    /** A family paying the balance days after they travelled. */
    public function test_a_remaining_customer_collection_can_be_recorded_after_completion(): void
    {
        $this->seedPermissions();
        $departure = $this->completedOperation();
        $booking = $departure->bookings->first();

        $collection = app(RecordJourneyCustomerCollection::class)->handle(
            $booking->fresh(),
            $this->journeyAdmin(),
            ['amount' => '50.00', 'received_by' => CollectionRecipient::Company->value],
        );

        $this->assertSame('50.00', $collection->amount);
        $this->assertSame(JourneyBookingStatus::Completed, $booking->fresh()->status, 'Settling money does not reopen the booking.');
    }

    /** What the departure actually cost, which is only known afterwards. */
    public function test_actual_operating_expenses_can_be_reconciled_after_completion(): void
    {
        $this->seedPermissions();
        $departure = $this->completedOperation();

        $expense = $this->recordDepartureExpense($departure->fresh(), 'Attraction permits', '2400.00');

        $this->assertSame(ActualExpenseStatus::Incurred, $expense->status);
        $this->assertSame('2400.00', $expense->amount_egp);
        $this->assertSame(JourneyDepartureStatus::Completed, $departure->fresh()->status);
    }

    public function test_the_transportation_fee_can_be_paid_after_completion(): void
    {
        $this->seedPermissions();
        $departure = $this->completedOperation();

        $paid = app(RecordTransportationFeePayment::class)->handle(
            $departure->fresh(),
            $this->journeyAdmin(),
            ['amount_egp' => '4000.00'],
        );

        $this->assertSame('4000.00', $paid->transportation_fee_paid_egp);
        $this->assertNotNull($paid->transportation_fee_paid_at);
        $this->assertSame(JourneyDepartureStatus::Completed, $paid->status);
    }

    public function test_the_guide_can_be_paid_after_completion(): void
    {
        $this->seedPermissions();
        $departure = $this->completedOperation();

        $paid = app(RecordTourGuidePayment::class)->handle(
            $departure->fresh(),
            $this->journeyAdmin(),
            ['amount_egp' => '1500.00'],
        );

        $this->assertSame('1500.00', $paid->tour_guide_paid_egp);
        $this->assertNotNull($paid->tour_guide_paid_at);
        $this->assertSame(JourneyDepartureStatus::Completed, $paid->status);
    }

    /**
     * Cash a driver took from a customer on a completed journey is the
     * company's money in their pocket, and it is handed over through the
     * driver's own ledger — not through the departure.
     */
    public function test_cash_a_driver_collected_is_handed_over_through_the_driver_ledger(): void
    {
        $this->seedPermissions();
        $departure = $this->completedOperation();
        $driver = $departure->driver;

        app(RecordJourneyCustomerCollection::class)->handle(
            $departure->bookings->first()->fresh(),
            $this->journeyAdmin(),
            [
                'amount' => '120.00',
                'received_by' => CollectionRecipient::Driver->value,
                'driver_id' => $driver->id,
            ],
        );

        $ledger = app(DriverLedger::class);
        $this->assertSame('120.00', $ledger->journeyCollectionsTotal($driver));

        $handover = app(RecordDriverCashHandover::class)->handle($driver, $this->journeyAdmin(), [
            'amount_usd' => '120.00',
            'handed_over_at' => now()->toDateTimeString(),
        ]);

        $this->assertSame('120.00', $handover->amount_usd);
        $this->assertSame('120.00', $ledger->netHandoversTotal($driver));
        $this->assertSame(JourneyDepartureStatus::Completed, $departure->fresh()->status);
    }

    /** Settlement does not need, and does not grant, a reopened record. */
    public function test_settlement_never_reopens_the_completed_records(): void
    {
        $this->seedPermissions();
        $departure = $this->completedOperation();

        $this->recordDepartureExpense($departure->fresh(), 'Lunch', '900.00');
        app(RecordTransportationFeePayment::class)->handle($departure->fresh(), $this->journeyAdmin(), ['amount_egp' => '4000.00']);
        app(RecordTourGuidePayment::class)->handle($departure->fresh(), $this->journeyAdmin(), ['amount_egp' => '1500.00']);

        $fresh = $departure->fresh();

        $this->assertSame(JourneyDepartureStatus::Completed, $fresh->status);
        $this->assertSame('4000.00', $fresh->transportation_fee_earned_egp, 'The frozen earning is untouched by paying it.');
        $this->assertNotNull($fresh->completed_at);

        foreach ($fresh->bookings as $booking) {
            $this->assertSame(JourneyBookingStatus::Completed, $booking->status);
        }
    }

    /** A journey with no guide creates no guide obligation to settle. */
    public function test_a_departure_without_a_guide_has_no_guide_payment_to_make(): void
    {
        $this->seedPermissions();
        $journey = Journey::factory()->withOperatingCosts()->create(['guide_service_item_key' => null]);
        $this->configureExchangeRate();
        $date = today()->subDay()->toDateString();

        $departure = JourneyDeparture::factory()->for($journey)->create([
            'driver_id' => Driver::factory()->create()->id,
            'agreed_transportation_fee_egp' => '4000.00',
            'departure_date' => $date,
        ]);

        JourneyBooking::factory()->for($journey)->confirmed()
            ->travellingOn($date)
            ->create(['journey_departure_id' => $departure->id]);

        $completed = $this->completeDeparture($departure->fresh());

        $this->assertNull($completed->agreed_guide_fee_egp);
        $this->assertNull($completed->tour_guide_id);
    }
}
