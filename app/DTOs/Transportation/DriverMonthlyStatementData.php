<?php

namespace App\DTOs\Transportation;

use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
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
        /**
         * The journey side of the same month. Separate collections, not a
         * merged list: every line stays attributable to the booking it came
         * from, while the totals above are the two sources summed exactly
         * once each.
         *
         * @var Collection<int, JourneyBooking>
         */
        public readonly Collection $journeyBookings = new Collection,
        /** @var Collection<int, JourneyCustomerCollection> */
        public readonly Collection $journeyCollections = new Collection,
        /** @var Collection<int, JourneyBooking> */
        public readonly Collection $journeyBookingsAwaitingCollection = new Collection,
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
     * This month's journeys as statement lines, each carrying the
     * compensation that was frozen onto it at completion.
     *
     * @return list<array<string, mixed>>
     */
    public function journeyLines(): array
    {
        $lines = [];

        foreach ($this->journeyBookings as $booking) {
            $lines[] = [
                'booking' => $booking,
                'reference' => $booking->reference,
                'journey' => $booking->journey?->title,
                'completed_at' => $booking->completed_at,
                'price' => Money::of($booking->final_price_amount),
                'compensation_type' => $booking->driver_compensation_type?->value,
                'compensation_percentage' => Money::parse($booking->driver_compensation_percentage),
                'compensation_amount' => Money::of($booking->driver_compensation_earned_amount),
                'has_collection' => $booking->isCustomerCollected(),
            ];
        }

        return $lines;
    }

    /** Earnings split by where the work came from; the two add up to earnedCommissions(). */
    public function transportationEarnedCommissions(): string
    {
        return $this->total('transportation_earned_commissions');
    }

    public function journeyEarnedCompensation(): string
    {
        return $this->total('journey_earned_compensation');
    }

    /** Collections split the same way; the two add up to collectionsTotal(). */
    public function transportationCollectionsTotal(): string
    {
        return $this->total('transportation_collections');
    }

    public function journeyCollectionsTotal(): string
    {
        return $this->total('journey_collections');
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
