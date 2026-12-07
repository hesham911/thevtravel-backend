<?php

namespace App\Services\Transportation;

use App\DTOs\Transportation\DriverMonthlyStatementData;
use App\Enums\Transportation\CashHandoverEntryType;
use App\Enums\Transportation\SettlementEntryType;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use Illuminate\Support\Carbon;

/**
 * Assembles a driver's monthly statement from the ledger.
 *
 * Every figure is derived here and now; nothing is read from a stored total.
 * That is what makes a correction posted today show up the next time any
 * month is opened, and what stops a statement disagreeing with the ledger it
 * is supposed to summarise.
 *
 * Two rules shape every query below.
 *
 * 1. Each entry counts in the month it actually happened in. Collections are
 *    dated by when the cash changed hands, handovers by when the company
 *    received it, settlements by when they were posted — never by the
 *    completion date of the trip they relate to. An October handover
 *    covering September trips is October activity, and attributing it to
 *    September would make both months wrong.
 *
 * 2. Outstanding balances carry forward. The opening figures are the
 *    cumulative balances at the last instant of the previous month, taken
 *    with the ledger's as-of cutoff rather than stored, so no balance can be
 *    lost at a month boundary.
 *
 * Month boundaries are computed in the application timezone — the same one
 * the lifecycle timestamps are stored in — so "October" means the same thing
 * here as it does on a booking.
 */
class DriverStatementBuilder
{
    public function __construct(private readonly DriverLedger $ledger) {}

    /** Builds the statement for a driver and period, creating its row on first use. */
    public function build(Driver $driver, int $year, int $month): DriverMonthlyStatementData
    {
        return $this->forStatement(DriverMonthlyStatement::forPeriod($driver, $year, $month));
    }

    public function forStatement(DriverMonthlyStatement $statement): DriverMonthlyStatementData
    {
        $driver = $statement->driver;
        $start = $statement->periodStart();
        $end = $statement->periodEnd();
        // The instant before this month began: the cumulative position the
        // month opens with. Taking it from the previous month's end rather
        // than from stored totals is what makes carry-forward automatic.
        $openingCutoff = $start->copy()->subSecond();

        return new DriverMonthlyStatementData(
            driver: $driver,
            statement: $statement,
            periodStart: $start,
            periodEnd: $end,
            opening: $this->ledger->balances($driver, asOf: $openingCutoff),
            closing: $this->ledger->balances($driver, asOf: $end),
            current: $this->ledger->balances($driver),
            completedBookings: $this->ledger->completedBookings($driver, from: $start, asOf: $end),
            bookingsAwaitingCollection: $this->ledger->completedBookingsAwaitingCollection($driver, from: $start, asOf: $end),
            collections: $driver->customerCollections()
                ->whereBetween('collected_at', [$start, $end])
                ->with('booking')
                ->get(),
            handovers: $driver->cashHandovers()
                ->whereBetween('handed_over_at', [$start, $end])
                ->with(['receivedBy', 'reversedHandover'])
                ->get(),
            refunds: $driver->collectionRefunds()
                ->whereBetween('refunded_at', [$start, $end])
                ->with('collection.booking')
                ->get(),
            settlementEntries: $driver->settlementEntries()
                ->whereBetween('settled_at', [$start, $end])
                ->with(['recordedBy', 'reversedEntry'])
                ->get(),
            totals: [
                'completed_revenue' => $this->ledger->completedRevenueTotal($driver, from: $start, asOf: $end),
                'earned_commissions' => $this->ledger->earnedCommissionsTotal($driver, from: $start, asOf: $end),
                'collections' => $this->ledger->collectionsTotal($driver, from: $start, asOf: $end),
                // The transfer figures split out. They are the
                // breakdown of the totals above, never an addition to them.
                'transportation_earned_commissions' => $this->ledger->transportationEarnedCommissionsTotal($driver, from: $start, asOf: $end),
                // In POUNDS, and named so. The journey transportation fee
                // is an EGP obligation and is reported on its own line
                // rather than inside 'earned_commissions', which is dollars.
                // A statement that summed the two would be wrong by the
                // exchange rate with nothing to show it.
                'journey_transportation_earned_egp' => $this->ledger->journeyTransportationEarnedEgp($driver, from: $start, asOf: $end),
                'journey_transportation_paid_egp' => $this->ledger->journeyTransportationPaidEgp($driver, from: $start, asOf: $end),
                'journey_transportation_payable_egp' => $this->ledger->journeyTransportationPayableEgp($driver, from: $start, asOf: $end),
                'transportation_collections' => $this->ledger->transportationCollectionsTotal($driver, from: $start, asOf: $end),
                'journey_collections' => $this->ledger->journeyCollectionsTotal($driver, from: $start, asOf: $end),
                'transportation_completed_revenue' => $this->ledger->transportationCompletedRevenueTotal($driver, from: $start, asOf: $end),
                'journey_completed_revenue' => $this->ledger->journeyCompletedRevenueTotal($driver, from: $start, asOf: $end),
                'handovers' => $this->ledger->netHandoversTotal($driver, from: $start, asOf: $end),
                'handovers_posted' => $this->ledger->handoverTotalOfType($driver, CashHandoverEntryType::Handover, $start, $end),
                'handover_reversals' => $this->ledger->handoverTotalOfType($driver, CashHandoverEntryType::Reversal, $start, $end),
                'driver_funded_refunds' => $this->ledger->driverFundedRefundsTotal($driver, from: $start, asOf: $end),
                'company_funded_refunds' => $this->ledger->companyFundedRefundsTotal($driver, from: $start, asOf: $end),
                'commission_payments' => $this->ledger->netCommissionPaymentsTotal($driver, from: $start, asOf: $end),
                'offsets' => $this->ledger->netOffsetsTotal($driver, from: $start, asOf: $end),
                'offsets_applied' => $this->ledger->settlementTotalOfType($driver, SettlementEntryType::Offset, $start, $end),
                'offset_reversals' => $this->ledger->settlementTotalOfType($driver, SettlementEntryType::OffsetReversal, $start, $end),
            ],
            journeyDepartures: $this->ledger->completedJourneyDepartures($driver, from: $start, asOf: $end),
            journeyCollections: $this->ledger->journeyCollections($driver, from: $start, asOf: $end),
            journeyBookingsAwaitingCollection: $this->ledger->completedJourneyBookingsAwaitingCollection($driver, from: $start, asOf: $end),
        );
    }

    /**
     * The months worth offering in a statement picker: every month in which
     * anything financial or operational happened for this driver, plus the
     * current one, newest first.
     *
     * Built from the ledger rather than from the statements table, so a month
     * with activity is offered before anyone has ever opened its statement.
     *
     * @return list<array{year: int, month: int, label: string}>
     */
    public function availablePeriods(Driver $driver): array
    {
        $dates = collect([
            ...$driver->completedBookings()->whereNotNull('completed_at')->pluck('completed_at'),
            ...$driver->completedJourneyDepartures()->whereNotNull('completed_at')->pluck('completed_at'),
            ...$driver->customerCollections()->pluck('collected_at'),
            ...$driver->journeyCustomerCollections()->pluck('collected_at'),
            ...$driver->cashHandovers()->pluck('handed_over_at'),
            ...$driver->settlementEntries()->pluck('settled_at'),
            ...$driver->collectionRefunds()->pluck('refunded_at'),
            now(),
        ]);

        return $dates
            ->filter()
            ->map(fn ($date): Carbon => Carbon::parse($date)->setTimezone(config('app.timezone')))
            ->map(fn (Carbon $date): array => [
                'year' => (int) $date->format('Y'),
                'month' => (int) $date->format('n'),
                'label' => $date->translatedFormat('F Y'),
            ])
            ->unique(fn (array $period): string => $period['year'].'-'.$period['month'])
            ->sortByDesc(fn (array $period): string => sprintf('%04d-%02d', $period['year'], $period['month']))
            ->values()
            ->all();
    }
}
