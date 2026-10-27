<?php

namespace App\DTOs\Transportation;

use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Models\TransportationBooking;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * One driver's month, assembled.
 *
 * The distinction this object exists to keep is the one a monthly statement
 * most often gets wrong: what happened DURING the month, versus what was
 * already outstanding when it began.
 *
 *   opening   the two balances as they stood at the last instant of the
 *             previous month — the carry forward.
 *   activity  only entries dated inside this month, each counted in the
 *             month it actually happened in. An October collection against a
 *             September trip is October activity, however the trip is dated.
 *   closing   the two balances at the last instant of this month: opening
 *             plus this month's movements, which is how the monthly view
 *             reconciles to the cumulative ledger rather than drifting from
 *             it.
 *   current   the balances right now, which differ from closing only when
 *             looking at a month that has already ended.
 *
 * Nothing here is stored. Every figure is derived from the ledger when the
 * statement is read, so a correction posted today is reflected the next time
 * any month is opened.
 *
 * @phpstan-type TripLine array{booking: \App\Models\TransportationBooking, commission_percentage: ?string, commission_amount: string, fare: string}
 */
final class DriverMonthlyStatementData
{
    /**
     * @param  Collection<int, TransportationBooking>  $completedBookings
     * @param  Collection<int, TransportationBooking>  $bookingsAwaitingCollection
     * @param  Collection<int, TransportationCustomerCollection>  $collections
     * @param  Collection<int, DriverCashHandover>  $handovers
     * @param  Collection<int, TransportationCollectionRefund>  $refunds
     * @param  Collection<int, DriverSettlementEntry>  $settlementEntries
     * @param  array<string, string>  $totals
     */
    public function __construct(
        public readonly Driver $driver,
        public readonly DriverMonthlyStatement $statement,
        public readonly CarbonInterface $periodStart,
        public readonly CarbonInterface $periodEnd,
        public readonly DriverBalances $opening,
        public readonly DriverBalances $closing,
        public readonly DriverBalances $current,
        public readonly Collection $completedBookings,
        public readonly Collection $bookingsAwaitingCollection,
        public readonly Collection $collections,
        public readonly Collection $handovers,
        public readonly Collection $refunds,
        public readonly Collection $settlementEntries,
        public readonly array $totals,
    ) {}

    public function total(string $key): string
    {
        return Money::of($this->totals[$key] ?? Money::ZERO);
    }

    /** Fares of the trips completed in this month — revenue, not earnings. */
    public function completedRevenue(): string
    {
        return $this->total('completed_revenue');
    }

    /** Commission the driver earned on this month's completed trips. */
    public function earnedCommissions(): string
    {
        return $this->total('earned_commissions');
    }

    public function collectionsTotal(): string
    {
        return $this->total('collections');
    }

    /** Handovers less reversals, dated inside this month. */
    public function handoversTotal(): string
    {
        return $this->total('handovers');
    }

    public function driverFundedRefundsTotal(): string
    {
        return $this->total('driver_funded_refunds');
    }

    public function companyFundedRefundsTotal(): string
    {
        return $this->total('company_funded_refunds');
    }

    public function commissionPaymentsTotal(): string
    {
        return $this->total('commission_payments');
    }

    public function offsetsTotal(): string
    {
        return $this->total('offsets');
    }

    /** The net figure's direction, for a label beside the amount. */
    public function netDirection(): string
    {
        return match (true) {
            $this->current->driverOwesCompany() => 'driver_owes_company',
            $this->current->companyOwesDriver() => 'company_owes_driver',
            default => 'balanced',
        };
    }

    /**
     * This month's trips as statement lines, each carrying the commission
     * percentage that was snapshotted on it. The percentages can differ
     * between lines in the same month — a rate change part-way through is
     * exactly what the snapshot exists to preserve.
     *
     * @return list<array<string, mixed>>
     */
    public function tripLines(): array
    {
        $lines = [];

        foreach ($this->completedBookings as $booking) {
            $lines[] = [
                'booking' => $booking,
                'reference' => $booking->reference,
                'completed_at' => $booking->completed_at,
                'fare' => Money::of($booking->confirmed_price_usd),
                'commission_percentage' => Money::parse($booking->driver_commission_percentage),
                'commission_amount' => Money::of($booking->driver_commission_amount_usd),
                'has_collection' => $booking->hasRecordedCollection(),
            ];
        }

        return $lines;
    }

    /**
     * Whether the month's own movements explain the difference between the
     * opening and closing balances — the reconciliation check the statement
     * screen asserts, so a figure that silently fails to add up is visible
     * rather than merely wrong.
     */
    public function reconciles(): bool
    {
        $expectedReceivable = Money::subtract(
            Money::add($this->opening->companyReceivable, $this->collectionsTotal()),
            $this->handoversTotal(),
            $this->driverFundedRefundsTotal(),
            $this->offsetsTotal(),
        );

        $expectedPayable = Money::subtract(
            Money::add($this->opening->driverPayable, $this->earnedCommissions()),
            $this->commissionPaymentsTotal(),
            $this->offsetsTotal(),
        );

        return Money::compare($expectedReceivable, $this->closing->companyReceivable) === 0
            && Money::compare($expectedPayable, $this->closing->driverPayable) === 0;
    }
}
