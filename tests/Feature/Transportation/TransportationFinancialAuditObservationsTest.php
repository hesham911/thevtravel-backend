<?php

namespace Tests\Feature\Transportation;

use App\Actions\Transportation\AssignDriverToBooking;
use App\Actions\Transportation\CancelTransportationBooking;
use App\Actions\Transportation\ConfirmTransportationBooking;
use App\Enums\Transportation\DriverStatementStatus;
use App\Enums\Transportation\RefundFundingSource;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Models\TransportationBooking;
use App\Services\Transportation\DriverStatementBuilder;
use App\Support\Transportation\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

class TransportationFinancialAuditObservationsTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        $this->configureCommission('20.00');
    }

    public function test_public_transportation_cancellation_and_refund_preserve_cash_history_and_reconcile(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-01 09:00:00'));
        $driver = Driver::factory()->create();
        $booking = $this->publicConfirmedBooking($driver, '160.00');
        $collection = $this->recordCollection($booking);
        $admin = $this->financeAdmin();
        $this->assertTrue($admin->can('cancel', $booking));

        app(CancelTransportationBooking::class)->handle($booking, $admin, 'Customer requested cancellation');
        $refund = $this->recordRefund($collection, '160.00', RefundFundingSource::DriverCash);
        $statement = app(DriverStatementBuilder::class)->build($driver, 2026, 11);

        $this->assertSame(TransportationBookingStatus::Cancelled, $booking->fresh()->status);
        $this->assertSame('160.00', $booking->fresh()->confirmed_price_usd);
        $this->assertSame('160.00', $collection->fresh()->amount_usd);
        $this->assertSame('160.00', $refund->amount_usd);
        $this->assertSame($collection->getKey(), $refund->transportation_customer_collection_id);
        $this->assertSame('0.00', Money::subtract($collection->amount_usd, $collection->refunds()->sum('amount_usd')));
        $this->assertSame('160.00', $statement->collectionsTotal());
        $this->assertSame('160.00', $statement->driverFundedRefundsTotal());
        $this->assertSame('0.00', $statement->completedRevenue());
        $this->assertSame('0.00', $statement->earnedCommissions());
        $this->assertSame('0.00', $statement->closing->companyReceivable);
        $this->assertSame('0.00', $statement->closing->driverPayable);
        $this->assertTrue($statement->reconciles());
    }

    public function test_public_transportation_collection_completion_and_settlement_reconcile_to_zero(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-11-01 09:00:00'));
        $driver = Driver::factory()->create();
        $booking = $this->publicConfirmedBooking($driver, '1000.00');
        $this->assertFalse($booking->hasRecordedCollection());
        $collection = $this->recordCollection($booking);
        $this->travelTo(Carbon::parse('2026-11-03 18:00:00'));
        $this->assertTrue($this->financeAdmin()->can('complete', $booking));
        $this->complete($booking);
        $this->assertBalances($driver, companyReceivable: '1000.00', driverPayable: '200.00');

        $this->recordHandover($driver, '700.00', ['idempotency_key' => 'audit-e-first-handover']);
        $this->applyOffset($driver, '200.00', ['idempotency_key' => 'audit-e-offset']);
        $this->recordHandover($driver, '100.00', ['idempotency_key' => 'audit-e-final-handover']);
        $statement = app(DriverStatementBuilder::class)->build($driver, 2026, 11);

        $this->assertSame('1000.00', $booking->fresh()->confirmed_price_usd);
        $this->assertSame('1000.00', $collection->amount_usd);
        $this->assertSame('200.00', $booking->fresh()->driver_commission_amount_usd);
        $this->assertSame('1000.00', $statement->completedRevenue());
        $this->assertSame('1000.00', $statement->collectionsTotal());
        $this->assertSame('0.00', $statement->driverFundedRefundsTotal());
        $this->assertSame('0.00', $statement->companyFundedRefundsTotal());
        $this->assertSame('800.00', $statement->handoversTotal());
        $this->assertSame('200.00', $statement->offsetsTotal());
        $this->assertSame('0.00', $statement->commissionPaymentsTotal());
        $this->assertSame('0.00', $statement->closing->companyReceivable);
        $this->assertSame('0.00', $statement->closing->driverPayable);
        $this->assertTrue($statement->reconciles());
        $this->assertCount(1, $statement->completedBookings);
        $this->assertCount(1, $statement->collections);
        $this->assertCount(2, $statement->handovers);
    }

    public function test_backdating_is_rejected_and_a_closed_month_remains_stable(): void
    {
        Http::preventStrayRequests();
        $this->travelTo(Carbon::parse('2026-09-01 09:00:00'));
        $driver = Driver::factory()->create();
        $booking = $this->publicConfirmedBooking($driver, '500.00');
        $this->recordCollection($booking);
        $this->travelTo(Carbon::parse('2026-10-05 09:00:00'));
        $period = DriverMonthlyStatement::forPeriod($driver, 2026, 9);
        $this->closeStatement($period);
        $before = app(DriverStatementBuilder::class)->forStatement($period);

        try {
            $this->recordHandover($driver, '100.00', [
                'handed_over_at' => '2026-09-20 12:00:00',
                'idempotency_key' => 'audit-closed-period-backdate',
            ]);
            $this->fail('A closed accounting period accepted a backdated handover.');
        } catch (TransportationFinanceException $exception) {
            $this->assertStringContainsString($period->periodLabel(), $exception->getMessage());
        }
        $after = app(DriverStatementBuilder::class)->forStatement($period->fresh());

        $this->assertSame(DriverStatementStatus::Closed, $period->fresh()->status);
        $this->assertSame('500.00', $before->closing->companyReceivable);
        $this->assertSame('500.00', $after->closing->companyReceivable);
        $this->assertSame('0.00', $after->handoversTotal());
        $this->assertTrue($after->reconciles());
    }

    private function publicConfirmedBooking(Driver $driver, string $price): TransportationBooking
    {
        $response = $this->postJson('/api/public/transportation-bookings', [
            'full_name' => 'Financial Audit Guest',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'pickup_location' => 'Cairo Airport',
            'dropoff_location' => 'Cairo Hotel',
            'pickup_at' => now()->addDays(2)->setTime(9, 0)->toDateTimeString(),
            'trip_type' => 'one_way',
            'adults_count' => 1,
            'children_count' => 0,
            'young_children_count' => 0,
        ])->assertCreated()->assertJsonPath('data.status', 'pending');
        $booking = TransportationBooking::query()->where('reference', $response->json('data.reference'))->sole();
        $admin = $this->financeAdmin();
        $admin->givePermissionTo('transportation_bookings.assign_driver', 'transportation_bookings.confirm', 'transportation_bookings.cancel');
        $this->assertTrue($admin->can('assignDriver', $booking));
        $this->assertTrue($admin->can('confirm', $booking));
        app(AssignDriverToBooking::class)->handle($booking, $driver, $admin);
        app(ConfirmTransportationBooking::class)->handle($booking, $admin, [
            'price_usd' => $price,
            'pickup_at' => $booking->pickup_at,
        ]);

        return $booking;
    }
}
