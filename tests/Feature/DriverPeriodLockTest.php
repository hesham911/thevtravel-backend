<?php

namespace Tests\Feature;

use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Transportation\RecordCollectionRefund;
use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Filament\Resources\DriverResource\Pages\DriverMonthlyStatements;
use App\Filament\Resources\TransportationBookingResource\Pages\ViewTransportationBooking;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Transportation\DriverStatementBuilder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

class DriverPeriodLockTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    public static function postings(): array
    {
        return array_map(fn (string $operation): array => [$operation], array_combine(
            $keys = ['collection', 'journey_collection', 'refund_driver', 'refund_company', 'handover',
                'commission_payment', 'offset', 'handover_reversal', 'settlement_reversal',
                'transport_completion', 'journey_completion'], $keys));
    }

    #[DataProvider('postings')]
    public function test_every_domain_posting_respects_the_closed_effective_period(string $operation): void
    {
        $this->seedPermissions();
        $this->configureCommission('20.00');
        $this->travelTo('2026-09-20 12:00:00');
        $driver = Driver::factory()->create();
        $earned = $this->confirmedBooking($driver, '500.00');
        $collection = $this->recordCollection($earned);
        $this->complete($earned);
        $handover = $this->recordHandover($driver, '10.00');
        $offset = $this->applyOffset($driver, '10.00');
        $this->payCommission($driver, '10.00');
        $pending = $this->confirmedBooking($driver);
        // The journey side of the ledger hangs off the DEPARTURE: that is
        // what carries the driver and the single fee they earn for running
        // it. The booking is the customer's agreement travelling on it.
        // Dated before the clock this test travels to: completing a
        // departure that has not run yet is refused outright, and the
        // refusal under test here is the CLOSED PERIOD one.
        $departure = JourneyDeparture::factory()->crewed()->create([
            'driver_id' => $driver->id,
            'departure_date' => '2026-09-18',
        ]);
        $journey = JourneyBooking::factory()->confirmed()->create([
            'journey_departure_id' => $departure->id,
            'journey_id' => $departure->journey_id,
            'travel_date' => $departure->departure_date,
        ]);
        $admin = $this->financeAdmin();
        $admin->givePermissionTo('journey_finance.record_collection', 'journey_bookings.complete');
        $statement = DriverMonthlyStatement::forPeriod($driver, 2026, 9);
        $this->closeStatement($statement);
        $activityCount = Activity::count();

        try {
            match ($operation) {
                'collection' => $this->recordCollection($pending),
                'journey_collection' => app(RecordJourneyCustomerCollection::class)->handle($journey, $admin, ['received_by' => CollectionRecipient::Driver]),
                'refund_driver', 'refund_company' => app(RecordCollectionRefund::class)->handle($collection, $admin, [
                    'amount_usd' => '5.00', 'funded_by' => $operation === 'refund_driver' ? 'driver_cash' : 'company',
                ]),
                'handover' => $this->recordHandover($driver, '5.00'),
                'commission_payment' => $this->payCommission($driver, '5.00'),
                'offset' => $this->applyOffset($driver, '5.00'),
                'handover_reversal' => $this->reverseHandover($handover),
                'settlement_reversal' => $this->reverseSettlementEntry($offset),
                'transport_completion' => $this->complete($pending),
                'journey_completion' => app(CompleteJourneyDeparture::class)->handle($admin, $departure),
            };
            $this->fail('A ledger mutation bypassed the closed period: '.$operation);
        } catch (TransportationFinanceException $exception) {
            $this->assertSame(TransportationFinanceException::statementClosed($statement->periodLabel())->getMessage(), $exception->getMessage());
        }

        $data = app(DriverStatementBuilder::class)->forStatement($statement->fresh());
        $this->assertSame('480.00', $data->closing->companyReceivable);
        $this->assertSame('80.00', $data->closing->driverPayable);
        $this->assertSame($activityCount, Activity::count());
        $this->assertTrue($data->reconciles());
    }

    public function test_an_earlier_unclosed_month_cannot_change_a_later_closed_carry_forward(): void
    {
        $this->seedPermissions();
        $this->travelTo('2026-10-10 12:00:00');
        $driver = Driver::factory()->create();
        $this->recordCollection($this->confirmedBooking($driver, '500.00'));
        $this->closeStatement(DriverMonthlyStatement::forPeriod($driver, 2026, 10));

        $this->expectException(TransportationFinanceException::class);
        $this->recordHandover($driver, '100.00', ['handed_over_at' => '2026-08-20']);
    }

    public function test_current_period_reversal_preserves_the_original_closed_statement(): void
    {
        $this->seedPermissions();
        $this->travelTo('2026-09-20 12:00:00');
        $driver = Driver::factory()->create();
        $this->recordCollection($this->confirmedBooking($driver, '500.00'));
        $handover = $this->recordHandover($driver, '100.00');
        $period = DriverMonthlyStatement::forPeriod($driver, 2026, 9);
        $this->closeStatement($period);
        $this->travelTo('2026-10-05 12:00:00');

        $reversal = $this->reverseHandover($handover);

        $this->assertSame($handover->id, $reversal->reverses_handover_id);
        $this->assertModelExists($handover);
        $this->assertSame('400.00', app(DriverStatementBuilder::class)->forStatement($period)->closing->companyReceivable);
        $this->assertSame('500.00', $this->ledger()->balances($driver)->companyReceivable);
    }

    public function test_filament_handover_rejects_a_closed_effective_month_from_an_open_statement(): void
    {
        $this->seedPermissions();
        $this->travelTo('2026-09-20 12:00:00');
        $driver = Driver::factory()->create();
        $this->recordCollection($this->confirmedBooking($driver, '500.00'));
        $period = DriverMonthlyStatement::forPeriod($driver, 2026, 9);
        $this->closeStatement($period);
        $this->travelTo('2026-10-05 12:00:00');
        $admin = $this->financeAdmin();
        $admin->givePermissionTo('drivers.view');
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(DriverMonthlyStatements::class, ['record' => $driver->id, 'year' => 2026, 'month' => 10])
            ->callAction('recordCashHandover', ['amount_usd' => '100.00', 'handed_over_at' => '2026-09-20 12:00:00'])
            ->assertNotified(TransportationFinanceException::statementClosed($period->periodLabel())->getMessage());

        $this->assertDatabaseCount('driver_cash_handovers', 0);
        $this->assertSame('500.00', app(DriverStatementBuilder::class)->forStatement($period)->closing->companyReceivable);
    }

    public function test_filament_completion_reports_the_closed_period_without_mutating_the_booking(): void
    {
        $this->seedPermissions();
        $this->configureCommission('20.00');
        $this->travelTo('2026-09-20 12:00:00');
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver);
        $period = DriverMonthlyStatement::forPeriod($driver, 2026, 9);
        $this->closeStatement($period);
        $this->actingAs($this->financeAdmin(), 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ViewTransportationBooking::class, ['record' => $booking->id])
            ->callAction('complete')
            ->assertNotified(TransportationFinanceException::statementClosed($period->periodLabel())->getMessage());

        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->completed_at);
        $this->assertNull($booking->fresh()->driver_commission_amount_usd);
    }

    public function test_posted_financial_entries_cannot_be_edited_or_deleted(): void
    {
        $this->seedPermissions();
        $driver = Driver::factory()->create();
        $entry = $this->recordCollection($this->confirmedBooking($driver));
        try {
            $entry->update(['amount_usd' => '5.00']);
            $this->fail('Posted financial history was edited.');
        } catch (\DomainException) {
            $this->assertSame('100.00', $entry->fresh()->amount_usd);
        }
        $this->expectException(\DomainException::class);
        $entry->fresh()->delete();
    }

    public function test_a_stale_pre_completion_model_cannot_rewrite_closed_revenue(): void
    {
        $this->seedPermissions();
        $this->configureCommission('20.00');
        $this->travelTo('2026-09-20 12:00:00');
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver);
        $stale = $booking->fresh();
        $this->complete($booking);
        $this->closeStatement(DriverMonthlyStatement::forPeriod($driver, 2026, 9));

        try {
            $stale->forceFill(['confirmed_price_usd' => '1.00'])->save();
            $this->fail('A stale pre-completion model changed closed revenue.');
        } catch (TransportationFinanceException) {
            $this->assertSame('100.00', $booking->fresh()->confirmed_price_usd);
        }
    }

    public function test_completed_earning_cannot_be_modified_after_closure(): void
    {
        $this->seedPermissions();
        $this->configureCommission('20.00');
        $this->travelTo('2026-09-20 12:00:00');
        $driver = Driver::factory()->create();
        $booking = $this->complete($this->confirmedBooking($driver));
        $this->closeStatement(DriverMonthlyStatement::forPeriod($driver, 2026, 9));

        $this->expectException(TransportationFinanceException::class);
        $booking->forceFill(['driver_commission_amount_usd' => '1.00'])->save();
    }
}
