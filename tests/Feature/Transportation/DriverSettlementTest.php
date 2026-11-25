<?php

namespace Tests\Feature\Transportation;

use App\Enums\Transportation\DriverStatementStatus;
use App\Enums\Transportation\SettlementEntryType;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Services\Transportation\DriverStatementBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

/**
 * Settling a driver's account: offsets, commission payments, reversals and
 * closing a period.
 *
 * The scenario at the top is the one the module exists for, and it is worth
 * reading as a whole: it is the full month's accounting from the first
 * collected fare to both balances reaching zero, and it is where "no amount
 * is counted twice" is actually checked.
 */
class DriverSettlementTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPermissions();
        $this->configureCommission('20.00');
    }

    // ── The worked example, end to end ─────────────────────────────────────

    /**
     * $1,000 collected from customers, $700 handed over, $200 of commission
     * earned, a $200 offset and a final $100 payment to the company — after
     * which both balances are zero and nothing has been counted twice.
     */
    public function test_the_full_monthly_settlement_workflow_clears_both_balances(): void
    {
        $driver = Driver::factory()->create();

        // Five $200 trips: $1,000 of fares, $200 of commission at 20%.
        foreach (range(1, 5) as $ignored) {
            $booking = $this->confirmedBooking($driver, '200.00');
            $this->complete($booking);
            $this->recordCollection($booking->refresh());
        }

        $this->assertBalances($driver, companyReceivable: '1000.00', driverPayable: '200.00');

        // Cash handed over during the month, in two instalments.
        $this->recordHandover($driver, '400.00');
        $this->recordHandover($driver, '300.00');

        $this->assertBalances($driver, companyReceivable: '300.00', driverPayable: '200.00');

        $balances = $this->ledger()->balances($driver);
        $this->assertSame('100.00', $balances->netSettlement());
        $this->assertTrue($balances->driverOwesCompany());

        // The offset: both balances go down by the same $200, once each.
        $this->applyOffset($driver, '200.00');

        $this->assertBalances($driver, companyReceivable: '100.00', driverPayable: '0.00');

        // The driver pays the remaining $100 to the company.
        $this->recordHandover($driver, '100.00');

        $this->assertBalances($driver, companyReceivable: '0.00', driverPayable: '0.00');

        $final = $this->ledger()->balances($driver);
        $this->assertSame('0.00', $final->netSettlement());
        $this->assertTrue($final->isFullySettled());

        // Nothing counted twice: each component appears exactly once, at the
        // figure it was posted at.
        $this->assertSame('1000.00', $final->component('collections'));
        $this->assertSame('800.00', $final->component('handovers'));
        $this->assertSame('200.00', $final->component('commissions'));
        $this->assertSame('200.00', $final->component('offsets'));
        $this->assertSame('0.00', $final->component('commission_payments'));

        $this->assertSame(1, DriverSettlementEntry::query()
            ->where('entry_type', SettlementEntryType::Offset->value)
            ->count());
        $this->assertSame(3, $driver->cashHandovers()->count());
    }

    /**
     * The same account settled the other way: the company pays the
     * commission in cash instead of offsetting it. The two routes must reach
     * the same place without the handovers and the payment interfering.
     */
    public function test_a_commission_payment_settles_the_payable_without_touching_the_receivable(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '1000.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        $this->assertBalances($driver, companyReceivable: '1000.00', driverPayable: '200.00');

        $this->payCommission($driver, '200.00');

        // The payable is gone; the driver is still holding all the cash.
        $this->assertBalances($driver, companyReceivable: '1000.00', driverPayable: '0.00');

        $this->recordHandover($driver, '1000.00');

        $this->assertBalances($driver, companyReceivable: '0.00', driverPayable: '0.00');
    }

    // ── Offsets ────────────────────────────────────────────────────────────

    public function test_a_partial_offset_leaves_the_remainder_on_both_balances(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');

        $this->applyOffset($driver, '40.00');

        // 20% of 500 is 100 earned; 40 offset leaves 60 payable and 460 owed.
        $this->assertBalances($driver, companyReceivable: '460.00', driverPayable: '60.00');
    }

    public function test_an_offset_larger_than_the_smaller_balance_is_refused(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage('$100.00');

        // The payable is only $100, so $150 would push it negative.
        $this->applyOffset($driver, '150.00');
    }

    public function test_an_offset_is_refused_when_either_balance_is_zero(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '300.00');
        $this->complete($booking);
        // Commission earned, but nothing collected — so there is no
        // receivable to offset against.

        $this->assertBalances($driver, companyReceivable: '0.00', driverPayable: '60.00');

        $this->expectException(TransportationFinanceException::class);

        $this->applyOffset($driver, '10.00');
    }

    public function test_offsets_cannot_be_applied_twice_for_the_same_amount(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');

        $this->applyOffset($driver, '100.00');
        $this->assertBalances($driver, companyReceivable: '400.00', driverPayable: '0.00');

        // The payable is exhausted; a second offset has nothing to work with.
        $this->expectException(TransportationFinanceException::class);

        $this->applyOffset($driver, '100.00');
    }

    public function test_a_repeated_submission_with_the_same_idempotency_key_posts_once(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');

        $this->applyOffset($driver, '50.00', ['idempotency_key' => 'settle-abc-123']);

        try {
            $this->applyOffset($driver, '50.00', ['idempotency_key' => 'settle-abc-123']);
            $this->fail('A duplicate posting should have been refused.');
        } catch (TransportationFinanceException $exception) {
            $this->assertSame(__('admin.transportation_finance.error_duplicate_posting'), $exception->getMessage());
        }

        $this->assertSame(1, DriverSettlementEntry::query()->where('driver_id', $driver->getKey())->count());
        $this->assertBalances($driver, companyReceivable: '450.00', driverPayable: '50.00');
    }

    public function test_reversing_an_offset_restores_both_balances(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $offset = $this->applyOffset($driver, '100.00');

        $this->assertBalances($driver, companyReceivable: '400.00', driverPayable: '0.00');

        $reversal = $this->reverseSettlementEntry($offset);

        $this->assertSame(SettlementEntryType::OffsetReversal, $reversal->entry_type);
        $this->assertSame($offset->getKey(), $reversal->reverses_entry_id);
        $this->assertBalances($driver, companyReceivable: '500.00', driverPayable: '100.00');

        // The original is kept, not deleted — both rows are on the record.
        $this->assertDatabaseHas('driver_settlement_entries', ['id' => $offset->getKey()]);
    }

    public function test_an_entry_cannot_be_reversed_twice(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $offset = $this->applyOffset($driver, '100.00');
        $this->reverseSettlementEntry($offset);

        $this->expectException(TransportationFinanceException::class);

        $this->reverseSettlementEntry($offset->refresh());
    }

    public function test_a_reversal_cannot_itself_be_reversed(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $reversal = $this->reverseSettlementEntry($this->applyOffset($driver, '100.00'));

        $this->expectException(TransportationFinanceException::class);

        $this->reverseSettlementEntry($reversal);
    }

    // ── Commission payments ────────────────────────────────────────────────

    public function test_partial_commission_payments_are_supported(): void
    {
        $driver = $this->driverWithBalances(collected: '1000.00', fare: '1000.00');

        $this->payCommission($driver, '80.00');
        $this->payCommission($driver, '70.00');

        $this->assertBalances($driver, companyReceivable: '1000.00', driverPayable: '50.00');
    }

    public function test_a_commission_payment_above_the_outstanding_payable_is_refused(): void
    {
        $driver = $this->driverWithBalances(collected: '1000.00', fare: '1000.00');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage('$200.00');

        $this->payCommission($driver, '250.00');
    }

    public function test_reversing_a_commission_payment_restores_only_the_payable(): void
    {
        $driver = $this->driverWithBalances(collected: '1000.00', fare: '1000.00');
        $payment = $this->payCommission($driver, '200.00');

        $this->assertBalances($driver, companyReceivable: '1000.00', driverPayable: '0.00');

        $this->reverseSettlementEntry($payment);

        $this->assertBalances($driver, companyReceivable: '1000.00', driverPayable: '200.00');
    }

    public function test_a_zero_or_negative_amount_is_refused(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');

        foreach (['0', '0.00', '-10.00'] as $amount) {
            try {
                $this->applyOffset($driver, $amount);
                $this->fail("An amount of {$amount} should have been refused.");
            } catch (TransportationFinanceException $exception) {
                $this->assertSame(__('admin.transportation_finance.error_amount_not_positive'), $exception->getMessage());
            }
        }
    }

    // ── Closed periods ─────────────────────────────────────────────────────

    public function test_closing_a_statement_does_not_settle_or_pay_anything(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $statement = DriverMonthlyStatement::forPeriod($driver, (int) now()->format('Y'), (int) now()->format('n'));

        $closed = $this->closeStatement($statement);

        $this->assertSame(DriverStatementStatus::Closed, $closed->status);
        $this->assertNotNull($closed->closed_at);
        // Nothing was offset, paid or written off by closing.
        $this->assertBalances($driver, companyReceivable: '500.00', driverPayable: '100.00');
        $this->assertSame(0, $driver->settlementEntries()->count());
    }

    public function test_a_closed_period_refuses_further_postings(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $statement = DriverMonthlyStatement::forPeriod($driver, (int) now()->format('Y'), (int) now()->format('n'));
        $this->closeStatement($statement);

        foreach (
            [
                fn () => $this->applyOffset($driver, '10.00', [], $statement->refresh()),
                fn () => $this->payCommission($driver, '10.00', [], $statement->refresh()),
                fn () => $this->recordHandover($driver, '10.00', [], $statement->refresh()),
            ] as $posting
        ) {
            try {
                $posting();
                $this->fail('A posting into a closed period should have been refused.');
            } catch (TransportationFinanceException $exception) {
                $this->assertStringContainsString($statement->periodLabel(), $exception->getMessage());
            }
        }
    }

    public function test_a_closed_period_is_corrected_by_an_entry_outside_it_not_by_reopening(): void
    {
        $this->travelTo('2026-09-20 12:00:00');
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $offset = $this->applyOffset($driver, '100.00');
        $statement = DriverMonthlyStatement::forPeriod($driver, (int) now()->format('Y'), (int) now()->format('n'));
        $this->closeStatement($statement);

        $this->travelTo('2026-10-05 12:00:00');
        $this->reverseSettlementEntry($offset);

        $statement->refresh();
        $this->assertSame(DriverStatementStatus::Closed, $statement->status);
        $this->assertNotNull($statement->closed_at);
        $this->assertBalances($driver, companyReceivable: '500.00', driverPayable: '100.00');
        $historical = app(DriverStatementBuilder::class)->forStatement($statement);
        $this->assertSame('400.00', $historical->closing->companyReceivable);
        $this->assertSame('0.00', $historical->closing->driverPayable);
        $this->assertSame('100.00', $historical->offsetsTotal());
    }

    public function test_a_statement_cannot_be_closed_twice(): void
    {
        $driver = Driver::factory()->create();
        $statement = DriverMonthlyStatement::forPeriod($driver, (int) now()->format('Y'), (int) now()->format('n'));
        $this->closeStatement($statement);

        $this->expectException(TransportationFinanceException::class);

        $this->closeStatement($statement->refresh());
    }

    // ── Statement status semantics ─────────────────────────────────────────

    public function test_statement_status_follows_the_ledger_rather_than_being_typed(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $statement = DriverMonthlyStatement::forPeriod($driver, (int) now()->format('Y'), (int) now()->format('n'));

        $this->assertSame(DriverStatementStatus::Open, $statement->status);

        $this->applyOffset($driver, '50.00', [], $statement);
        $this->assertSame(DriverStatementStatus::PartiallySettled, $statement->refresh()->status);

        $this->applyOffset($driver, '50.00', [], $statement->refresh());
        $this->recordHandover($driver, '400.00', [], $statement->refresh());
        $this->assertSame(DriverStatementStatus::Settled, $statement->refresh()->status);
        $this->assertBalances($driver, companyReceivable: '0.00', driverPayable: '0.00');
    }

    // ── Transaction integrity ──────────────────────────────────────────────

    public function test_a_refused_settlement_posts_nothing_at_all(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');

        $before = DriverSettlementEntry::query()->count();

        try {
            $this->applyOffset($driver, '999.00');
        } catch (TransportationFinanceException) {
            // Expected.
        }

        $this->assertSame($before, DriverSettlementEntry::query()->count());
        $this->assertBalances($driver, companyReceivable: '500.00', driverPayable: '100.00');
    }

    // ── Authorization ──────────────────────────────────────────────────────

    public function test_settling_requires_the_settlement_permission(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $readOnly = $this->adminWith('driver_settlements.view');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_unauthorized'));

        $this->applyOffset($driver, '10.00', [], null, $readOnly);
    }

    public function test_reversing_requires_its_own_permission(): void
    {
        $driver = $this->driverWithBalances(collected: '500.00', fare: '500.00');
        $offset = $this->applyOffset($driver, '100.00');

        // Holding settle but not reverse is not enough: undoing a posted
        // entry is a different responsibility from making one.
        $settler = $this->adminWith('driver_settlements.view', 'driver_settlements.settle');

        $this->expectException(TransportationFinanceException::class);

        $this->reverseSettlementEntry($offset, $settler);
    }

    public function test_closing_a_period_requires_its_own_permission(): void
    {
        $driver = Driver::factory()->create();
        $statement = DriverMonthlyStatement::forPeriod($driver, (int) now()->format('Y'), (int) now()->format('n'));
        $settler = $this->adminWith('driver_settlements.view', 'driver_settlements.settle');

        $this->expectException(TransportationFinanceException::class);

        $this->closeStatement($statement, $settler);
    }

    /**
     * A driver who has completed one trip for `fare` and had `collected`
     * recorded against it — the starting point most of these tests need.
     */
    private function driverWithBalances(string $collected, string $fare): Driver
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, $fare);
        $this->complete($booking);
        $this->recordCollection($booking->refresh(), ['amount_usd' => $collected]);

        return $driver;
    }
}
