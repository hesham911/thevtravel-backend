<?php

namespace App\DTOs\Journeys;

use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;

/**
 * What one departure of a journey costs to run for a party of a given size,
 * and the adult selling price that follows from it.
 *
 * The cost side is EGP because that is what suppliers are paid. The selling
 * side is USD because that is what the customer is charged. Both are carried
 * so the figure can be explained — "the van is 9 000 pounds, the guide 3 000,
 * and eight permits and lunches come to 24 000" is an answer; "$113 per
 * adult" on its own is not.
 *
 * This object is the reference calculation, NOT the booking total. It prices
 * the party as if every traveller paid the adult fare, because that is what
 * the day costs regardless of who is in the van. What each traveller
 * actually pays is the approved age policy applied to `adultPriceUsd` —
 * children at half, under-fives free — and the booking total is the sum of
 * those. The gap between the two is a real discount the operation grants,
 * and keeping them as separate figures is what makes it visible rather than
 * hidden in an averaged rate.
 *
 * Every amount is a decimal string. Nothing here is a float.
 */
final class JourneyOperatingPrice
{
    /**
     * Names the calculation that produced these figures, stored on every
     * booking. A version rather than a flag, so the model after this one can
     * be told apart from it without inferring from which columns are filled.
     */
    public const MODEL_VERSION = 'cost-based-v1';

    public function __construct(
        public readonly JourneyBookingType $bookingType,
        public readonly int $travelerCount,
        public readonly VehicleCategory $vehicle,
        public readonly string $egpPerUsd,
        public readonly string $markupPercentage,
        public readonly string $vehicleCostEgp,
        public readonly string $guideCostEgp,
        public readonly string $permitCostPerTravelerEgp,
        public readonly string $mealCostPerTravelerEgp,
        public readonly string $fixedCostEgp,
        public readonly string $variableCostEgp,
        public readonly string $totalCostEgp,
        public readonly string $totalCostUsd,
        public readonly string $baseSellingTotalUsd,
        public readonly string $adultPriceUsd,
        public readonly array $extraLines = [],
    ) {}

    public function modelVersion(): string
    {
        return $this->extraLines === [] ? self::MODEL_VERSION : 'cost-based-v2';
    }

    /**
     * What the operation keeps if every traveller pays the adult fare — the
     * reference margin, before any age discount.
     */
    public function referenceProfitUsd(): string
    {
        return Money::subtract($this->baseSellingTotalUsd, $this->totalCostUsd);
    }

    /** The whole-dollar adult price times the party size: all-adults revenue. */
    public function allAdultRevenueUsd(): string
    {
        return Money::of(bcmul($this->adultPriceUsd, (string) $this->travelerCount, Money::SCALE));
    }

    /**
     * The profit on a party of all adults at the rounded-up adult price. A
     * cent or two above referenceProfitUsd(), because rounding each adult
     * price up is a rounding gain and it belongs to the operation.
     */
    public function allAdultProfitUsd(): string
    {
        return Money::subtract($this->allAdultRevenueUsd(), $this->totalCostUsd);
    }

    /**
     * Gross profit margin as a percentage of revenue — the figure a finance
     * reader expects when they say "margin", which is NOT the markup. A 35%
     * markup is a 25.9% margin.
     */
    public function grossMarginPercentage(): string
    {
        $revenue = $this->allAdultRevenueUsd();

        if (Money::isZero($revenue)) {
            return Money::ZERO;
        }

        $profit = $this->allAdultProfitUsd();

        return Money::of(bcmul(bcdiv($profit, $revenue, Egp::WORKING_SCALE), '100', Egp::WORKING_SCALE));
    }

    /** The profit on a real traveller mix, given the booking total it produced. */
    public function profitOnRevenue(int|float|string|null $bookingTotalUsd): string
    {
        return Money::subtract($bookingTotalUsd, $this->totalCostUsd);
    }

    /**
     * Whether a booking total of this size fails to cover the day's cost.
     *
     * Possible with a legitimate traveller mix: four travellers of whom two
     * are under five pay for two, while the van, the guide and four permits
     * are all still bought. The warning says so; it never changes the price,
     * because the price is what the customer was quoted and the discount is
     * one the operation chose to grant.
     */
    public function isLossMaking(int|float|string|null $bookingTotalUsd): bool
    {
        return Money::isNegative($this->profitOnRevenue($bookingTotalUsd));
    }

    /**
     * The cost lines as data, for the booking snapshot and the admin
     * preview. EGP amounts only — these never reach a public payload.
     *
     * @return array<string, mixed>
     */
    public function costBreakdown(): array
    {
        return [
            'currency' => Egp::CURRENCY,
            'vehicle_category' => $this->vehicle->value,
            'vehicle_cost' => $this->vehicleCostEgp,
            'guide_cost' => $this->guideCostEgp,
            'permit_cost_per_traveler' => $this->permitCostPerTravelerEgp,
            'meal_cost_per_traveler' => $this->mealCostPerTravelerEgp,
            'traveler_count' => $this->travelerCount,
            'fixed_cost' => $this->fixedCostEgp,
            'variable_cost' => $this->variableCostEgp,
            'total_cost' => $this->totalCostEgp,
            'additional_expenses' => $this->extraLines,
        ];
    }

    /**
     * Everything the booking snapshot needs to explain this price years
     * later without reading the journey row again.
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'pricing_model' => $this->modelVersion(),
            'booking_type' => $this->bookingType->value,
            'traveler_count' => $this->travelerCount,
            'vehicle_category' => $this->vehicle->value,
            'vehicle_capacity' => [
                'min' => $this->vehicle->minCapacity(),
                'max' => $this->vehicle->maxCapacity(),
            ],
            'egp_per_usd' => $this->egpPerUsd,
            'markup_percentage' => $this->markupPercentage,
            'costs_egp' => $this->costBreakdown(),
            'total_cost_usd' => $this->totalCostUsd,
            'base_selling_total_usd' => $this->baseSellingTotalUsd,
            'adult_price_usd' => $this->adultPriceUsd,
        ];
    }

    /**
     * The same price shaped for a public payload.
     *
     * Costs, markup and the exchange rate are deliberately absent. A
     * customer is entitled to the price and to how their party was counted;
     * what the operation pays its suppliers and what it adds on top is not
     * part of the sale, and publishing it would hand every competitor the
     * operation's cost base.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'booking_type' => $this->bookingType->value,
            'traveler_count' => $this->travelerCount,
            'adult_price' => $this->adultPriceUsd,
            'currency' => Money::CURRENCY,
        ];
    }
}
