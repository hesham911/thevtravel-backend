<?php

namespace App\DTOs\Journeys;

use App\Enums\Journeys\VehicleCategory;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;

/**
 * What one departure earns and what it costs — the only place the two meet.
 *
 * The figure that exists at no other level. Two merged Group bookings of
 * four share one van and one guide: priced per booking the operation appears
 * to pay for two vans and two guides, and the margin report shows a loss
 * that never happened.
 *
 * Two currencies, and they are never mixed
 * ----------------------------------------
 * Revenue is USD, because that is what the customer agreed to pay. Every
 * cost is EGP, because that is what the company agreed to pay — the
 * combined transportation fee with the driver, the guide's fee, and each
 * real expense on the ground. Nothing here adds a pound to a dollar. The
 * costs are converted once, at `reportingEgpPerUsd`, and only to put a
 * profit figure in the currency the business reports in; the pound amounts
 * stay authoritative and are carried alongside.
 *
 * Revenue is READ, never recomputed. Each booking carries the price its
 * customer agreed to; adding them up is the whole of it. Merging and
 * un-merging move this object's cost side and leave its revenue alone,
 * which is the property that makes merging safe to do.
 *
 * Three cost figures, not one
 * ---------------------------
 *   estimated   the budget. Live from the journey's configuration while the
 *               departure is being planned, read from the frozen snapshot
 *               once it has completed — so a later configuration or rate
 *               change cannot rewrite what an operation was expected to
 *               cost.
 *   obligations the two agreed fees, counted once each however many
 *               bookings travel.
 *   expenses    what was really spent on the ground, itemised.
 *
 * The actual cost is obligations plus expenses. The transportation fee is
 * not also an expense line and the guide fee is not either; each real-world
 * cost is counted exactly once, which is what the correction to this domain
 * was about.
 *
 * Unknown is never zero
 * ---------------------
 * A fee nobody has agreed, an expense nobody has established, a missing
 * rate: each makes the actual profit null rather than flattering. A zero
 * substituted for an unknown cost reports a profit the company has not made
 * and reads as good news, so nobody questions it. `completeness()` says what
 * is missing so an operator can close the gap instead of being shown a
 * number.
 */
final class JourneyDepartureEconomics
{
    /**
     * @param  string|null  $estimatedCostEgp  null when the journey is not configured for this party
     * @param  string|null  $agreedTransportationFeeEgp  null when nobody has agreed it yet
     * @param  string|null  $actualExpensesEgp  null while nothing is recorded or a line is unresolved
     * @param  list<string>  $warnings  translated, for an operator to read
     */
    public function __construct(
        public readonly int $passengerCount,
        public readonly int $bookingCount,
        public readonly ?VehicleCategory $vehicle,
        public readonly ?int $vehicleCapacity,
        public readonly string $revenueUsd,
        public readonly ?string $estimatedCostEgp,
        public readonly ?string $agreedTransportationFeeEgp,
        public readonly ?string $agreedGuideFeeEgp,
        public readonly ?string $actualExpensesEgp,
        public readonly ?string $reportingEgpPerUsd,
        public readonly int $legacyPricedBookingCount,
        public readonly array $warnings,
        /** True once the estimate is read from the frozen snapshot rather than recomputed. */
        public readonly bool $estimateIsFrozen = false,
        /**
         * True while some applicable expense has not been entered or
         * explicitly answered — whether nobody opened a line for it at all
         * or opened one and left the figure unestablished.
         */
        public readonly bool $hasUnresolvedExpenses = false,
        /**
         * Whether this departure's journey actually includes a guide's
         * service. False for a journey that runs with a driver alone, and
         * for one whose guide is an extra nobody on board chose: such a
         * departure owes no guide fee, and waiting for one would leave it
         * permanently incomplete.
         */
        public readonly bool $guideServiceApplies = true,
        /** @var list<string> the unresolved expenses, by name, for an operator to act on */
        public readonly array $unresolvedExpenseLabels = [],
    ) {}

    // ── The budget ───────────────────────────────────────────────────────

    public function isEstimable(): bool
    {
        return $this->estimatedCostEgp !== null && $this->reportingEgpPerUsd !== null;
    }

    public function estimatedCostUsd(): ?string
    {
        return $this->isEstimable()
            ? Money::of(Egp::toUsd($this->estimatedCostEgp, $this->reportingEgpPerUsd))
            : null;
    }

    /**
     * Revenue less estimated cost. Null when the cost cannot be estimated: a
     * profit computed against an unknown cost is not a conservative
     * estimate, it is a wrong number.
     */
    public function estimatedProfitUsd(): ?string
    {
        $cost = $this->estimatedCostUsd();

        return $cost === null ? null : Money::subtract($this->revenueUsd, $cost);
    }

    /**
     * Whether this departure is projected to lose money. False when the cost
     * is unknown — an unknown cost is not evidence of a loss, and flagging
     * it as one would train operators to ignore the flag.
     */
    public function isLossMaking(): bool
    {
        $profit = $this->estimatedProfitUsd();

        return $profit !== null && Money::isNegative($profit);
    }

    // ── The agreed obligations ───────────────────────────────────────────

    /** Whether an agreed fee this departure actually owes is still missing. */
    public function hasUnagreedObligations(): bool
    {
        if ($this->agreedTransportationFeeEgp === null) {
            return true;
        }

        return $this->guideServiceApplies && $this->agreedGuideFeeEgp === null;
    }

    /**
     * The two agreed fees in EGP, counted once each.
     *
     * Null while either is unagreed, for the same reason the profit is: an
     * obligation nobody has agreed is an unknown cost, and summing it as
     * zero understates what the company is about to owe.
     */
    public function obligationsEgp(): ?string
    {
        if ($this->hasUnagreedObligations()) {
            return null;
        }

        // A journey with no guide adds nothing for one. That is an absent
        // obligation, not a zero substituted for an unknown: there is
        // nothing to find out.
        return $this->guideServiceApplies
            ? Egp::add($this->agreedTransportationFeeEgp, $this->agreedGuideFeeEgp)
            : Egp::of($this->agreedTransportationFeeEgp);
    }

    // ── What it really cost ──────────────────────────────────────────────

    /**
     * Obligations plus recorded expenses, in EGP. Each real-world cost once.
     *
     * Null while anything required is missing. An operator is told what
     * (see completeness()) rather than shown a figure built on a guess.
     */
    public function actualCostEgp(): ?string
    {
        $obligations = $this->obligationsEgp();

        if ($obligations === null || $this->actualExpensesEgp === null) {
            return null;
        }

        return Egp::add($obligations, $this->actualExpensesEgp);
    }

    public function actualCostUsd(): ?string
    {
        $egp = $this->actualCostEgp();

        return $egp === null || $this->reportingEgpPerUsd === null
            ? null
            : Money::of(Egp::toUsd($egp, $this->reportingEgpPerUsd));
    }

    public function actualProfitUsd(): ?string
    {
        $cost = $this->actualCostUsd();

        return $cost === null ? null : Money::subtract($this->revenueUsd, $cost);
    }

    /**
     * Actual less estimated cost, in EGP — the variance an operations review
     * actually asks about, in the currency both were agreed in.
     *
     * Positive means the morning cost more than it was budgeted to. Null
     * when either side is unknown, because a variance against an unknown is
     * not a small variance.
     *
     * Subtracted with bcsub directly rather than through Egp, deliberately:
     * Egp refuses negative amounts because a cost cannot be negative, and a
     * variance very much can — coming in under budget is the usual case.
     */
    public function costVarianceEgp(): ?string
    {
        $actual = $this->actualCostEgp();

        return $actual === null || $this->estimatedCostEgp === null
            ? null
            : bcsub($actual, $this->estimatedCostEgp, Egp::SCALE);
    }

    public function hasActualCosts(): bool
    {
        return $this->actualExpensesEgp !== null || ! $this->hasUnagreedObligations();
    }

    // ── Is this report finished? ─────────────────────────────────────────

    /**
     * What is still missing before the actual profit means anything.
     *
     * An empty list means the report is complete. Anything in it is a
     * reason the actual figures above are null, named so somebody can act
     * on it rather than wondering why the screen is blank.
     *
     * @return list<string>
     */
    public function completeness(): array
    {
        $missing = [];

        if ($this->agreedTransportationFeeEgp === null) {
            $missing[] = 'transportation_fee';
        }

        if ($this->guideServiceApplies && $this->agreedGuideFeeEgp === null) {
            $missing[] = 'guide_fee';
        }

        if ($this->hasUnresolvedExpenses) {
            $missing[] = 'unresolved_expenses';
        } elseif ($this->actualExpensesEgp === null) {
            $missing[] = 'actual_expenses';
        }

        if ($this->reportingEgpPerUsd === null) {
            $missing[] = 'exchange_rate';
        }

        return $missing;
    }

    public function isFinanciallyComplete(): bool
    {
        return $this->completeness() === [];
    }

    /** Whether any booking on this departure predates the cost model. */
    public function hasLegacyPricedBookings(): bool
    {
        return $this->legacyPricedBookingCount > 0;
    }
}
