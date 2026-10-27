<?php

namespace Tests\Feature\Transportation;

use App\Enums\Transportation\CashHandoverEntryType;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Support\Transportation\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

/**
 * The cash-handover ledger: money the company receives from a driver, and
 * the reversals that correct a mistaken entry.
 *
 * The rule the tests keep returning to is that a handover reduces what the
 * driver owes and nothing else — it is never a commission payment, and it
 * can never exceed what the driver was actually holding.
 */
class DriverCashHandoverTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPermissions();
        $this->configureCommission('20.00');
    }

    // ── Posting handovers ──────────────────────────────────────────────────

    public function test_a_full_handover_clears_the_company_receivable(): void
    {
        $driver = $this->driverHolding('300.00');
        $admin = $this->financeAdmin();

        $handover = $this->recordHandover($driver, '300.00', ['reference' => 'ENV-0041']);

        $this->assertSame(CashHandoverEntryType::Handover, $handover->entry_type);
        $this->assertSame('300.00', Money::parse($handover->amount_usd));
        $this->assertSame('USD', $handover->currency);
        $this->assertSame($admin->getKey(), $handover->received_by_admin_id);
        $this->assertSame('ENV-0041', $handover->reference);
        $this->assertNotNull($handover->handed_over_at);
        // The commission is untouched: a handover is not a payment to the
        // driver.
        $this->assertBalances($driver, companyReceivable: '0.00', driverPayable: '60.00');
        $this->assertDatabaseHas('activity_log', [
            'description' => 'driver_cash_handover.recorded',
            'causer_id' => $admin->getKey(),
        ]);
    }

    public function test_partial_handovers_leave_the_remainder_outstanding(): void
    {
        $driver = $this->driverHolding('500.00');

        $this->recordHandover($driver, '120.50');

        $this->assertBalances($driver, companyReceivable: '379.50', driverPayable: '100.00');
    }

    public function test_many_handovers_accumulate_across_the_month(): void
    {
        $driver = $this->driverHolding('1000.00');

        foreach (['100.00', '250.00', '50.25', '99.75'] as $amount) {
            $this->recordHandover($driver, $amount);
        }

        $this->assertSame(4, $driver->cashHandovers()->count());
        $this->assertSame('500.00', $this->ledger()->netHandoversTotal($driver));
        $this->assertBalances($driver, companyReceivable: '500.00', driverPayable: '200.00');
    }

    public function test_one_handover_covers_collections_from_several_bookings(): void
    {
        $driver = Driver::factory()->create();

        foreach (['80.00', '120.00', '200.00'] as $fare) {
            $booking = $this->confirmedBooking($driver, $fare);
            $this->complete($booking);
            $this->recordCollection($booking->refresh());
        }

        // A single handover, not tied to any booking, settles all three.
        $handover = $this->recordHandover($driver, '400.00');

        $this->assertBalances($driver, companyReceivable: '0.00', driverPayable: '80.00');
        $this->assertArrayNotHasKey('transportation_booking_id', $handover->getAttributes());
    }

    public function test_a_handover_beyond_the_outstanding_receivable_is_refused(): void
    {
        $driver = $this->driverHolding('200.00');

        try {
            $this->recordHandover($driver, '250.00');
            $this->fail('An excess handover should have been refused.');
        } catch (TransportationFinanceException $exception) {
            $this->assertStringContainsString('$200.00', $exception->getMessage());
        }

        $this->assertSame(0, DriverCashHandover::query()->count());
        $this->assertBalances($driver, companyReceivable: '200.00', driverPayable: '40.00');
    }

    public function test_a_handover_is_refused_when_the_driver_owes_nothing(): void
    {
        $driver = Driver::factory()->create();
        // Commission earned but no cash collected: the company owes the
        // driver, not the other way round, so there is nothing to hand over.
        $this->complete($this->confirmedBooking($driver, '300.00'));

        $this->expectException(TransportationFinanceException::class);

        $this->recordHandover($driver, '10.00');
    }

    public function test_a_handover_can_never_be_mistaken_for_a_commission_payment(): void
    {
        $driver = $this->driverHolding('500.00');

        $this->recordHandover($driver, '500.00');

        // The naive "commissions minus handovers" reading would make this
        // -400; the real position is that nothing is owed to the company and
        // the full commission is still owed to the driver.
        $balances = $this->ledger()->balances($driver);
        $this->assertSame('0.00', $balances->companyReceivable);
        $this->assertSame('100.00', $balances->driverPayable);
        $this->assertSame('-100.00', $balances->netSettlement());
        $this->assertTrue($balances->companyOwesDriver());
        $this->assertSame('0.00', $balances->component('commission_payments'));
    }

    public function test_a_zero_or_negative_handover_is_refused(): void
    {
        $driver = $this->driverHolding('200.00');

        foreach (['0.00', '-50.00'] as $amount) {
            try {
                $this->recordHandover($driver, $amount);
                $this->fail("A handover of {$amount} should have been refused.");
            } catch (TransportationFinanceException $exception) {
                $this->assertSame(
                    __('admin.transportation_finance.error_amount_not_positive'),
                    $exception->getMessage(),
                );
            }
        }
    }

    // ── Duplicate protection ───────────────────────────────────────────────

    public function test_a_resubmitted_handover_with_the_same_key_posts_once(): void
    {
        $driver = $this->driverHolding('500.00');

        $this->recordHandover($driver, '100.00', ['idempotency_key' => 'handover-form-77']);

        try {
            $this->recordHandover($driver, '100.00', ['idempotency_key' => 'handover-form-77']);
            $this->fail('A duplicate submission should have been refused.');
        } catch (TransportationFinanceException $exception) {
            $this->assertSame(
                __('admin.transportation_finance.error_duplicate_posting'),
                $exception->getMessage(),
            );
        }

        $this->assertSame(1, DriverCashHandover::query()->count());
        $this->assertBalances($driver, companyReceivable: '400.00', driverPayable: '100.00');
    }

    public function test_two_genuine_handovers_of_the_same_amount_are_both_accepted(): void
    {
        $driver = $this->driverHolding('500.00');

        // Distinct keys: these are two real envelopes, not one form sent
        // twice.
        $this->recordHandover($driver, '100.00', ['idempotency_key' => 'form-a']);
        $this->recordHandover($driver, '100.00', ['idempotency_key' => 'form-b']);

        $this->assertSame(2, DriverCashHandover::query()->count());
        $this->assertBalances($driver, companyReceivable: '300.00', driverPayable: '100.00');
    }

    // ── Reversals ──────────────────────────────────────────────────────────

    public function test_reversing_a_handover_puts_the_receivable_back(): void
    {
        $driver = $this->driverHolding('500.00');
        $handover = $this->recordHandover($driver, '200.00');

        $this->assertBalances($driver, companyReceivable: '300.00', driverPayable: '100.00');

        $reversal = $this->reverseHandover($handover);

        $this->assertSame(CashHandoverEntryType::Reversal, $reversal->entry_type);
        $this->assertSame($handover->getKey(), $reversal->reverses_handover_id);
        // Stored positive; the balance subtracts reversals rather than
        // relying on a sign.
        $this->assertSame('200.00', Money::parse($reversal->amount_usd));
        $this->assertBalances($driver, companyReceivable: '500.00', driverPayable: '100.00');
        // The original is kept.
        $this->assertDatabaseHas('driver_cash_handovers', ['id' => $handover->getKey()]);
    }

    public function test_a_handover_cannot_be_reversed_twice(): void
    {
        $driver = $this->driverHolding('500.00');
        $handover = $this->recordHandover($driver, '200.00');
        $this->reverseHandover($handover);

        try {
            $this->reverseHandover($handover->refresh());
            $this->fail('A second reversal should have been refused.');
        } catch (TransportationFinanceException $exception) {
            $this->assertSame(
                __('admin.transportation_finance.error_handover_already_reversed'),
                $exception->getMessage(),
            );
        }

        $this->assertBalances($driver, companyReceivable: '500.00', driverPayable: '100.00');
    }

    public function test_the_unique_index_refuses_a_second_reversal_of_one_handover(): void
    {
        $driver = $this->driverHolding('500.00');
        $handover = $this->recordHandover($driver, '200.00');
        DriverCashHandover::factory()->reversing($handover)->create();

        $this->expectException(UniqueConstraintViolationException::class);

        DriverCashHandover::factory()->reversing($handover)->create();
    }

    public function test_a_reversal_cannot_itself_be_reversed(): void
    {
        $driver = $this->driverHolding('500.00');
        $reversal = $this->reverseHandover($this->recordHandover($driver, '200.00'));

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_cannot_reverse_reversal'));

        $this->reverseHandover($reversal);
    }

    public function test_a_corrected_handover_is_reposted_at_the_right_figure(): void
    {
        $driver = $this->driverHolding('500.00');
        $wrong = $this->recordHandover($driver, '300.00');

        $this->reverseHandover($wrong);
        $this->recordHandover($driver, '30.00');

        // All three entries survive, and the balance reflects only the
        // corrected figure.
        $this->assertSame(3, $driver->cashHandovers()->count());
        $this->assertBalances($driver, companyReceivable: '470.00', driverPayable: '100.00');
    }

    // ── Authorization ──────────────────────────────────────────────────────

    public function test_posting_a_handover_requires_the_handover_permission(): void
    {
        $driver = $this->driverHolding('200.00');
        $viewer = $this->adminWith('driver_settlements.view');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_unauthorized'));

        $this->recordHandover($driver, '50.00', [], null, $viewer);
    }

    public function test_reversing_a_handover_requires_the_reverse_permission(): void
    {
        $driver = $this->driverHolding('200.00');
        $handover = $this->recordHandover($driver, '50.00');
        $cashier = $this->adminWith('driver_settlements.view', 'driver_settlements.handover');

        $this->expectException(TransportationFinanceException::class);

        $this->reverseHandover($handover, $cashier);
    }

    public function test_a_handover_is_immutable_and_undeletable_by_policy(): void
    {
        $driver = $this->driverHolding('200.00');
        $handover = $this->recordHandover($driver, '50.00');
        $superAdmin = Admin::factory()->create();
        $superAdmin->assignRole('super_admin');

        $this->assertFalse($superAdmin->can('update', $handover));
        $this->assertFalse($superAdmin->can('delete', $handover));
    }

    /** A driver holding `amount` of collected company cash from one trip. */
    private function driverHolding(string $amount): Driver
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, $amount);
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        return $driver;
    }
}
