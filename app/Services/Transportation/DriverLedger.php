<?php

namespace App\Services\Transportation;

use App\DTOs\Transportation\DriverBalances;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Transportation\CashHandoverEntryType;
use App\Enums\Transportation\RefundFundingSource;
use App\Enums\Transportation\SettlementEntryType;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverSettlementEntry;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Models\TransportationBooking;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The one place a driver's balances are calculated.
 *
 * Every screen, action and statement asks this service, so there is exactly
 * one definition of what a driver owes and what they are owed.
 *
 * Two kinds of work feed it. A driver may run transfers and may run
 * journeys, and each produces cash they collected and earnings they are
 * owed. Both are summed here, into the same two balances, because a driver
 * has one account with the company — not one per product. Each row stays
 * attributable to the booking it came from, so a statement can show the
 * split without ever counting a figure twice: the per-source methods below
 * are the breakdown, and the totals are their sum.
 *
 * Handovers, offsets and commission payments are not split by source at
 * all, and deliberately so: one handover covers whatever cash the driver
 * happens to be holding, and attributing it to a product would be an
 * invention.
 *
 * Every amount is USD, from either source. The business books, collects
 * and settles in one currency, so a balance is a straight sum and nothing
 * here has to ask what a figure is denominated in.
 *
 * The two obligations run in opposite directions and are never collapsed:
 *
 *   company receivable = recorded customer collections
 *                      − cash handed over (handovers − handover reversals)
 *                      − driver-funded customer refunds
 *                      − offsets applied to company receivables
 *
 *   driver payable     = earned driver commissions
 *                      − commission payments (payments − their reversals)
 *                      − offsets applied to driver payables
 *
 *   net settlement     = company receivable − driver payable
 *
 * An offset appears on BOTH lines and is subtracted once from each, which is
 * exactly what an offset is: the two obligations cancelling each other. It
 * is a recorded entry rather than something inferred from the difference, so
 * nothing has to be reverse-engineered later.
 *
 * What this service must never be mistaken for: the net settlement is NOT
 * commissions minus handovers. Those two figures sit on opposite sides of
 * the account — the handover reduces what the driver owes, the commission is
 * what the company owes — and subtracting one from the other conflates two
 * unrelated obligations and loses both.
 *
 * A company-funded refund is deliberately absent from the receivable line.
 * If the company refunded the customer itself, the driver is still holding
 * the collected cash and still owes it; subtracting the refund here as well
 * would discharge one obligation twice.
 *
 * Every figure is a two-decimal string summed with BCMath, never a float.
 *
 * `$asOf` is what makes carry-forward work. Passing the last instant of a
 * month gives the balances as they stood at the end of it, so a statement
 * can show what was outstanding at the start of its own period without
 * storing a snapshot — and each entry counts in the month it actually
 * happened in, never in the month the trip was completed.
 */
class DriverLedger
{
    /** Both balances, with the components they were built from. */
    public function balances(Driver $driver, ?CarbonInterface $asOf = null): DriverBalances
    {
        $collections = $this->collectionsTotal($driver, asOf: $asOf);
        $handovers = $this->netHandoversTotal($driver, asOf: $asOf);
        $driverFundedRefunds = $this->driverFundedRefundsTotal($driver, asOf: $asOf);
        $offsets = $this->netOffsetsTotal($driver, asOf: $asOf);
        $commissions = $this->earnedCommissionsTotal($driver, asOf: $asOf);
        $commissionPayments = $this->netCommissionPaymentsTotal($driver, asOf: $asOf);

        $companyReceivable = Money::subtract(
            $collections,
            $handovers,
            $driverFundedRefunds,
            $offsets,
        );

        $driverPayable = Money::subtract(
            $commissions,
            $commissionPayments,
            $offsets,
        );

        return DriverBalances::make($companyReceivable, $driverPayable, [
            'collections' => $collections,
            'handovers' => $handovers,
            'driver_funded_refunds' => $driverFundedRefunds,
            'company_funded_refunds' => $this->companyFundedRefundsTotal($driver, asOf: $asOf),
            'offsets' => $offsets,
            'commissions' => $commissions,
            'commission_payments' => $commissionPayments,
        ]);
    }

    /**
     * Cash the customers handed this driver, as recorded — from transfers
     * and journeys alike, because the driver is holding one pile of money.
     *
     * Dated by `collected_at` — when the money actually changed hands — not
     * by the booking's completion date. An October collection against a
     * September trip is October activity.
     */
    public function collectionsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::add(
            $this->transportationCollectionsTotal($driver, $from, $asOf),
            $this->journeyCollectionsTotal($driver, $from, $asOf),
        );
    }

    /** The transfer half of collectionsTotal(). */
    public function transportationCollectionsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::of(
            TransportationCustomerCollection::query()
                ->where('driver_id', $driver->getKey())
                ->when($from, fn ($query) => $query->where('collected_at', '>=', $from))
                ->when($asOf, fn ($query) => $query->where('collected_at', '<=', $asOf))
                ->sum('amount_usd')
        );
    }

    /** The journey half of collectionsTotal(). */
    public function journeyCollectionsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::of(
            $this->journeyCollectionsQuery($driver, $from, $asOf)->sum('amount')
        );
    }

    /** @return Builder<JourneyCustomerCollection> */
    private function journeyCollectionsQuery(Driver $driver, ?CarbonInterface $from, ?CarbonInterface $asOf)
    {
        return JourneyCustomerCollection::query()
            ->where('driver_id', $driver->getKey())
            ->when($from, fn ($query) => $query->where('collected_at', '>=', $from))
            ->when($asOf, fn ($query) => $query->where('collected_at', '<=', $asOf));
    }

    /**
     * The journey collections themselves, oldest first — a statement's
     * journey cash lines.
     *
     * @return Collection<int, JourneyCustomerCollection>
     */
    public function journeyCollections(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null)
    {
        return $this->journeyCollectionsQuery($driver, $from, $asOf)
            ->with('booking.journey')
            ->orderBy('collected_at')
            ->get();
    }

    /**
     * Cash the company has received from this driver: handovers less the
     * reversals that undid a mistaken entry.
     */
    public function netHandoversTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::subtract(
            $this->handoverTotalOfType($driver, CashHandoverEntryType::Handover, $from, $asOf),
            $this->handoverTotalOfType($driver, CashHandoverEntryType::Reversal, $from, $asOf),
        );
    }

    public function handoverTotalOfType(
        Driver $driver,
        CashHandoverEntryType $type,
        ?CarbonInterface $from = null,
        ?CarbonInterface $asOf = null,
    ): string {
        return Money::of(
            DriverCashHandover::query()
                ->where('driver_id', $driver->getKey())
                ->where('entry_type', $type->value)
                ->when($from, fn ($query) => $query->where('handed_over_at', '>=', $from))
                ->when($asOf, fn ($query) => $query->where('handed_over_at', '<=', $asOf))
                ->sum('amount_usd')
        );
    }

    /**
     * Refunds the driver paid out of the company's cash. Only these reduce
     * the receivable; a company-funded refund leaves the driver still
     * holding the money.
     */
    public function driverFundedRefundsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return $this->refundsTotalFundedBy($driver, RefundFundingSource::DriverCash, $from, $asOf);
    }

    /** Reported on a statement for completeness; never subtracted from a balance. */
    public function companyFundedRefundsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return $this->refundsTotalFundedBy($driver, RefundFundingSource::Company, $from, $asOf);
    }

    private function refundsTotalFundedBy(
        Driver $driver,
        RefundFundingSource $source,
        ?CarbonInterface $from,
        ?CarbonInterface $asOf,
    ): string {
        return Money::of(
            TransportationCollectionRefund::query()
                ->where('driver_id', $driver->getKey())
                ->where('funded_by', $source->value)
                ->when($from, fn ($query) => $query->where('refunded_at', '>=', $from))
                ->when($asOf, fn ($query) => $query->where('refunded_at', '<=', $asOf))
                ->sum('amount_usd')
        );
    }

    /**
     * Commission the driver has earned: the per-booking snapshots on the
     * trips they actually ran.
     *
     * Read from `completed_driver_id`, not `driver_id` — a reassignment must
     * not move an earning to someone who did not drive the trip — and only
     * from completed bookings, since a cancelled booking never earns a
     * commission whatever price it carried.
     *
     * The amount read is the snapshot taken at completion, so a later change
     * to the global percentage cannot rewrite what was earned.
     *
     * Dated by `completed_at`: the commission is earned when the trip is
     * completed.
     */
    public function earnedCommissionsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::add(
            $this->transportationEarnedCommissionsTotal($driver, $from, $asOf),
            $this->journeyEarnedCompensationTotal($driver, $from, $asOf),
        );
    }

    /** The transfer half of earnedCommissionsTotal(). */
    public function transportationEarnedCommissionsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::of(
            $this->completedBookingsQuery($driver, $from, $asOf)->sum('driver_commission_amount_usd')
        );
    }

    /**
     * What this driver earned on the journeys they actually ran.
     *
     * The same three rules as the transfer side. Read from
     * `completed_driver_id`, so a reassignment cannot move an earning to
     * someone who did not drive it; only from completed bookings, since a
     * cancelled journey earns nothing whatever price it carried; and from
     * the amount frozen at completion, so a later change to the agreement
     * cannot rewrite what was earned.
     *
     * Dated by `completed_at`: the compensation is earned when the journey
     * is performed.
     */
    public function journeyEarnedCompensationTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::of(
            $this->completedJourneyBookingsQuery($driver, $from, $asOf)->sum('driver_compensation_earned_amount')
        );
    }

    /**
     * The journeys this driver ran in a window, oldest first — the
     * statement's journey lines.
     *
     * @return Collection<int, JourneyBooking>
     */
    public function completedJourneyBookings(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null)
    {
        return $this->completedJourneyBookingsQuery($driver, $from, $asOf)
            ->with('journey')
            ->orderBy('completed_at')
            ->get();
    }

    /**
     * Completed journeys of this driver with no collection recorded against
     * them — cash that ought to be accounted for and is not.
     *
     * @return Collection<int, JourneyBooking>
     */
    public function completedJourneyBookingsAwaitingCollection(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null)
    {
        return $this->completedJourneyBookingsQuery($driver, $from, $asOf)
            ->whereDoesntHave('customerCollection')
            ->with('journey')
            ->orderBy('completed_at')
            ->get();
    }

    /** @return Builder<JourneyBooking> */
    private function completedJourneyBookingsQuery(Driver $driver, ?CarbonInterface $from, ?CarbonInterface $asOf)
    {
        return JourneyBooking::query()
            ->where('completed_driver_id', $driver->getKey())
            ->where('status', JourneyBookingStatus::Completed->value)
            ->when($from, fn ($query) => $query->where('completed_at', '>=', $from))
            ->when($asOf, fn ($query) => $query->where('completed_at', '<=', $asOf));
    }

    /**
     * Prices of the work this driver ran, transfers and journeys together —
     * the company's revenue from them, not the driver's own earnings.
     */
    public function completedRevenueTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::add(
            $this->transportationCompletedRevenueTotal($driver, $from, $asOf),
            $this->journeyCompletedRevenueTotal($driver, $from, $asOf),
        );
    }

    /** Fares of the trips this driver ran. */
    public function transportationCompletedRevenueTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::of(
            $this->completedBookingsQuery($driver, $from, $asOf)->sum('confirmed_price_usd')
        );
    }

    /** Agreed prices of the journeys this driver ran. */
    public function journeyCompletedRevenueTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::of(
            $this->completedJourneyBookingsQuery($driver, $from, $asOf)->sum('final_price_amount')
        );
    }

    /**
     * The trips this driver ran in a window, oldest first — the statement's
     * trip lines.
     *
     * @return Collection<int, TransportationBooking>
     */
    public function completedBookings(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null)
    {
        return $this->completedBookingsQuery($driver, $from, $asOf)
            ->orderBy('completed_at')
            ->get();
    }

    /** @return Builder<TransportationBooking> */
    private function completedBookingsQuery(Driver $driver, ?CarbonInterface $from, ?CarbonInterface $asOf)
    {
        return TransportationBooking::query()
            ->where('completed_driver_id', $driver->getKey())
            ->where('status', TransportationBookingStatus::Completed->value)
            ->when($from, fn ($query) => $query->where('completed_at', '>=', $from))
            ->when($asOf, fn ($query) => $query->where('completed_at', '<=', $asOf));
    }

    /** Offsets less their reversals. Subtracted from both balances. */
    public function netOffsetsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::subtract(
            $this->settlementTotalOfType($driver, SettlementEntryType::Offset, $from, $asOf),
            $this->settlementTotalOfType($driver, SettlementEntryType::OffsetReversal, $from, $asOf),
        );
    }

    /** Commission paid to the driver, less reversals. Reduces the payable only. */
    public function netCommissionPaymentsTotal(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null): string
    {
        return Money::subtract(
            $this->settlementTotalOfType($driver, SettlementEntryType::CommissionPayment, $from, $asOf),
            $this->settlementTotalOfType($driver, SettlementEntryType::CommissionPaymentReversal, $from, $asOf),
        );
    }

    public function settlementTotalOfType(
        Driver $driver,
        SettlementEntryType $type,
        ?CarbonInterface $from = null,
        ?CarbonInterface $asOf = null,
    ): string {
        return Money::of(
            DriverSettlementEntry::query()
                ->where('driver_id', $driver->getKey())
                ->where('entry_type', $type->value)
                ->when($from, fn ($query) => $query->where('settled_at', '>=', $from))
                ->when($asOf, fn ($query) => $query->where('settled_at', '<=', $asOf))
                ->sum('amount_usd')
        );
    }

    /**
     * Completed trips of this driver with no collection recorded against
     * them — cash that ought to be accounted for and is not. Highlighted
     * administratively rather than inferred as collected.
     *
     * @return Collection<int, TransportationBooking>
     */
    public function completedBookingsAwaitingCollection(Driver $driver, ?CarbonInterface $from = null, ?CarbonInterface $asOf = null)
    {
        return $this->completedBookingsQuery($driver, $from, $asOf)
            ->whereDoesntHave('customerCollection')
            ->orderBy('completed_at')
            ->get();
    }
}
