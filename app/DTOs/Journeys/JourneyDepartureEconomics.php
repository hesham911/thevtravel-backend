<?php

namespace App\DTOs\Journeys;

use App\Enums\Journeys\VehicleCategory;
use App\Support\Transportation\Money;

/**
 * What one departure is expected to earn and what it is expected to cost.
 *
 * The figure that only exists at this level. Two merged Group bookings of
 * four share one microbus and one guide: priced per booking the operation
 * would appear to pay for two vans and two guides, and the margin report
 * would show a loss that never happened. One vehicle, one guide, and the
 * per-head costs in proportion — which is exactly what the formula below
 * says.
 *
 * Revenue is READ, never recomputed. Each booking carries the price its
 * customer agreed to, at the exchange rate of the day it was taken; adding
 * them up is the whole of it. Merging and un-merging move this object's cost
 * side and leave its revenue side alone, which is the property that makes
 * merging safe to do.
 *
 * Costs are an ESTIMATE, at today's exchange rate, from the journey's
 * currently configured costs. `estimable` is false when the journey is
 * missing a cost for this party size or no rate is set — reported as
 * "cannot be estimated" rather than as zero, because a zero cost shows an
 * enormous profit on a departure nobody has priced.
 */
final class JourneyDepartureEconomics
{
    /**
     * @param  string|null  $estimatedCostEgp  null when the journey is not
     *                                         configured for this party
     * @param  string|null  $actualCostEgp  null until somebody records what
     *                                      was really paid
     * @param  list<string>  $warnings  translated, for an operator to read
     */
    public function __construct(
        public readonly int $passengerCount,
        public readonly int $bookingCount,
        public readonly ?VehicleCategory $vehicle,
        public readonly ?int $vehicleCapacity,
        public readonly string $revenueUsd,
        public readonly ?string $estimatedCostEgp,
        public readonly ?string $estimatedCostUsd,
        public readonly ?string $actualCostEgp,
        public readonly ?string $actualCostUsd,
        public readonly ?string $egpPerUsd,
        public readonly int $legacyPricedBookingCount,
        public readonly array $warnings,
        public readonly ?string $actualEgpPerUsd = null,
    ) {}

    public function isEstimable(): bool
    {
        return $this->estimatedCostUsd !== null;
    }

    /**
     * Revenue less estimated cost. Null when the cost cannot be estimated:
     * a profit figure computed against an unknown cost is not a conservative
     * estimate, it is a wrong number.
     */
    public function estimatedProfitUsd(): ?string
    {
        return $this->estimatedCostUsd === null
            ? null
            : Money::subtract($this->revenueUsd, $this->estimatedCostUsd);
    }

    /** Revenue less what was really paid, once that has been recorded. */
    public function actualProfitUsd(): ?string
    {
        return $this->actualCostUsd === null
            ? null
            : Money::subtract($this->revenueUsd, $this->actualCostUsd);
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

    public function hasActualCosts(): bool
    {
        return $this->actualCostEgp !== null;
    }

    /** Whether any booking on this departure predates the cost model. */
    public function hasLegacyPricedBookings(): bool
    {
        return $this->legacyPricedBookingCount > 0;
    }
}
