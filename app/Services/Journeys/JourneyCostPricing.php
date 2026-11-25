<?php

namespace App\Services\Journeys;

use App\DTOs\Journeys\JourneyOperatingPrice;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;

/**
 * What a journey costs to run, and the adult price that covers it.
 *
 * The one place the cost-based model is calculated. It replaced an
 * administrator typing a per-person figure into the catalogue: the price is
 * now derived from the day's real costs, so a journey cannot be sold below
 * what it costs to operate unless somebody deliberately set the markup that
 * way — and the Filament preview says so before they save.
 *
 * The formula, in the order it is applied:
 *
 *   fixed    = vehicle + guide                    (per departure)
 *   variable = travellers × (permit + lunch)      (per head, infants too)
 *   cost EGP = fixed + variable
 *   cost USD = cost EGP ÷ EGP-per-USD
 *   selling  = cost USD × (1 + markup ÷ 100)
 *   adult    = ceil(selling ÷ travellers)
 *
 * Three things about that sequence are load-bearing:
 *
 * 1. The division by the rate is done at scale 8 and the result is rounded
 *    to cents exactly once, at the end. Rounding in the middle moves the
 *    total by a cent or two per booking.
 *
 * 2. Markup is added to COST, not taken as a margin on revenue. 35% means
 *    ×1.35. The two are different numbers and the admin preview shows both.
 *
 * 3. The adult price is rounded UP to the whole dollar, by the approved
 *    policy. Down would sell the party fractionally below cost plus markup.
 *
 * Nothing is hardcoded. Every cost comes from the journey row, the rate from
 * the settings row, and a missing one is refused rather than defaulted —
 * because a quote built on a guessed rate or an assumed cost looks exactly
 * like a correct one.
 *
 * Infants count in full on the cost side. A permit is issued and a lunch is
 * bought for a two-year-old whatever the customer is charged for them; the
 * age discount is granted on the selling side, where it belongs, by
 * AgeBandPricing.
 */
class JourneyCostPricing
{
    /**
     * The adult selling price for a party of this size and type.
     *
     * @throws JourneyBookingException when the party size does not suit the
     *                                 type, or the journey or the rate is
     *                                 not fully configured for it
     */
    public function price(Journey $journey, JourneyBookingType $bookingType, int $travelerCount, ?string $selectedOption = null, ?int $adults = null, int $eligibleChildren = 0, bool $indicative = true): JourneyOperatingPrice
    {
        return $this->priceAtRate($journey, $bookingType, $travelerCount, $this->exchangeRate(), $selectedOption, $adults, $eligibleChildren, $indicative);
    }

    /**
     * The same calculation with the rate already in hand.
     *
     * The rate is threaded through rather than memoised on this object. The
     * catalogue prices every journey at every party size, which would be
     * hundreds of reads of a one-row table; but a memoised rate on a
     * request-lived service would also mean a quote taken after an
     * administrator changed the rate could still use the old one. Reading it
     * once per entry point and passing it down is both.
     */
    private function priceAtRate(
        Journey $journey,
        JourneyBookingType $bookingType,
        int $travelerCount,
        string $rate,
        ?string $selectedOption = null,
        ?int $adults = null,
        int $eligibleChildren = 0,
        bool $indicative = true,
    ): JourneyOperatingPrice {
        $bookingType->assertAccepts($travelerCount);
        if (strtoupper((string) ($journey->currency ?: Money::CURRENCY)) !== Money::CURRENCY) {
            throw JourneyBookingException::journeyPriceNotInUsd((string) $journey->currency);
        }
        $commercial = app(JourneyPublication::class)->commercialBlockers($journey);
        if ($commercial !== []) {
            throw JourneyBookingException::journeyPricingNotConfigured($commercial);
        }

        $vehicle = $bookingType->vehicleFor($travelerCount);
        $inputs = $this->inputs($journey, $bookingType, $vehicle);

        // ── Operating cost, in the currency the suppliers are paid ───────
        $fixedEgp = Egp::add($inputs['vehicle_cost'], $inputs['guide_cost']);
        $variableEgp = Egp::times(
            Egp::add($inputs['permit_cost'], $inputs['meal_cost']),
            $travelerCount,
        );
        $extraLines = app(JourneyExtras::class)->lines($journey, $travelerCount, $adults ?? $travelerCount, $eligibleChildren, $selectedOption, $indicative);
        foreach ($extraLines as $line) {
            if (in_array($line['basis'], ['per_booking', 'per_departure'], true)) {
                $fixedEgp = Egp::add($fixedEgp, $line['total_egp']);
            } else {
                $variableEgp = Egp::add($variableEgp, $line['total_egp']);
            }
        }
        $totalEgp = Egp::add($fixedEgp, $variableEgp);

        // ── Selling price, in the currency the customer pays ─────────────
        // One division, one markup, one rounding — in that order.
        $costUsdWide = Egp::toUsd($totalEgp, $rate);
        $sellingUsdWide = Egp::applyMarkup($costUsdWide, $inputs['markup']);

        $adultPrice = Egp::ceilToWholeUnit(
            bcdiv($sellingUsdWide, (string) $travelerCount, Egp::WORKING_SCALE)
        );

        return new JourneyOperatingPrice(
            bookingType: $bookingType,
            travelerCount: $travelerCount,
            vehicle: $vehicle,
            egpPerUsd: $rate,
            markupPercentage: $inputs['markup'],
            vehicleCostEgp: $inputs['vehicle_cost'],
            guideCostEgp: $inputs['guide_cost'],
            permitCostPerTravelerEgp: $inputs['permit_cost'],
            mealCostPerTravelerEgp: $inputs['meal_cost'],
            fixedCostEgp: $fixedEgp,
            variableCostEgp: $variableEgp,
            totalCostEgp: $totalEgp,
            totalCostUsd: Money::of($costUsdWide),
            baseSellingTotalUsd: Money::of($sellingUsdWide),
            adultPriceUsd: Money::of($adultPrice),
            extraLines: $extraLines,
        );
    }

    /**
     * Whether this journey can be quoted for this party at all — asked by
     * the catalogue and the booking form before offering a price, so an
     * unconfigured journey is shown as unavailable rather than failing at
     * submission.
     */
    public function canPrice(Journey $journey, JourneyBookingType $bookingType, int $travelerCount): bool
    {
        try {
            $this->price($journey, $bookingType, $travelerCount);

            return true;
        } catch (JourneyBookingException) {
            return false;
        }
    }

    /**
     * Which configured inputs a party of this size is still missing, by
     * field name — what the Filament preview lists and what the refusal
     * message names, so an administrator is told what to fill in rather than
     * that something is wrong.
     *
     * @return list<string>
     */
    public function missingInputsFor(
        Journey $journey,
        JourneyBookingType $bookingType,
        int $travelerCount,
        ?string $rate = null,
    ): array {
        if (! $bookingType->accepts($travelerCount)) {
            return [];
        }

        $vehicle = $bookingType->vehicleFor($travelerCount);

        $required = [
            'permit_cost_per_traveler_egp' => $journey->permit_cost_per_traveler_egp,
            'meal_cost_per_traveler_egp' => $journey->meal_cost_per_traveler_egp,
            'guide_cost_egp' => $journey->guide_cost_egp,
            $vehicle->costColumn() => $journey->{$vehicle->costColumn()},
            $this->markupColumn($bookingType) => $journey->{$this->markupColumn($bookingType)},
        ];

        $missing = [];

        foreach ($required as $field => $value) {
            if (Egp::parse($value) === null) {
                $missing[] = $field;
            }
        }

        if (($rate ?? JourneyPricingSetting::egpPerUsd()) === null) {
            $missing[] = 'egp_per_usd';
        }

        return $missing;
    }

    /**
     * The lowest adult price this journey can be booked at, across every
     * party size it is configured for — the honest figure behind a "from
     * $X per person" card.
     *
     * Lowest rather than smallest-party, because the per-head price FALLS as
     * the van fills: the vehicle and the guide are shared by more people. A
     * journey with no size configured at all returns null, which the
     * catalogue shows as "price on request" rather than falling back to the
     * old catalogue number.
     */
    public function lowestAdultPrice(Journey $journey): ?string
    {
        $rate = JourneyPricingSetting::egpPerUsd();

        if ($rate === null) {
            return null;
        }

        $lowest = null;

        foreach ($this->bookableSizes($journey, $rate) as $priced) {
            if ($lowest === null || Money::compare($priced->adultPriceUsd, $lowest) < 0) {
                $lowest = $priced->adultPriceUsd;
            }
        }

        return $lowest;
    }

    /**
     * Every party size this journey can actually be sold at, priced.
     *
     * @return list<JourneyOperatingPrice>
     */
    public function bookableSizes(Journey $journey, ?string $rate = null): array
    {
        $rate ??= JourneyPricingSetting::egpPerUsd();

        if ($rate === null) {
            return [];
        }

        $priced = [];

        foreach (JourneyBookingType::cases() as $bookingType) {
            foreach ($bookingType->supportedSizes() as $size) {
                try {
                    $priced[] = $this->priceAtRate($journey, $bookingType, $size, $rate);
                } catch (JourneyBookingException) {
                    // Not configured for this size. Skipped rather than
                    // reported: a journey priced for a microbus but not a
                    // minibus is a normal, sellable journey.
                    continue;
                }
            }
        }

        return $priced;
    }

    /**
     * The whole price table for the admin preview: every supported size,
     * priced where it can be and flagged with what is missing where it
     * cannot.
     *
     * @return list<array{booking_type: JourneyBookingType, traveler_count: int, vehicle: VehicleCategory, price: JourneyOperatingPrice|null, missing: list<string>}>
     */
    public function previewTable(Journey $journey): array
    {
        $rate = JourneyPricingSetting::egpPerUsd();
        $rows = [];

        foreach (JourneyBookingType::cases() as $bookingType) {
            foreach ($bookingType->supportedSizes() as $size) {
                $missing = $this->missingInputsFor($journey, $bookingType, $size, $rate);

                $rows[] = [
                    'booking_type' => $bookingType,
                    'traveler_count' => $size,
                    'vehicle' => $bookingType->vehicleFor($size),
                    'price' => $this->previewPrice($journey, $bookingType, $size, $rate),
                    'missing' => $missing,
                ];
            }
        }

        return $rows;
    }

    /**
     * The journey's configured cost inputs for this vehicle and type, as
     * decimal strings — or a refusal naming every one that is missing.
     *
     * One refusal listing all of them rather than failing on the first:
     * an administrator configuring a new journey should be told everything
     * it needs in one go.
     *
     * @return array{vehicle_cost: string, guide_cost: string, permit_cost: string, meal_cost: string, markup: string}
     */
    private function inputs(Journey $journey, JourneyBookingType $bookingType, VehicleCategory $vehicle): array
    {
        $markupColumn = $this->markupColumn($bookingType);

        $values = [
            'vehicle_cost' => [$vehicle->costColumn(), Egp::parse($journey->{$vehicle->costColumn()})],
            'guide_cost' => ['guide_cost_egp', Egp::parse($journey->guide_cost_egp)],
            'permit_cost' => ['permit_cost_per_traveler_egp', Egp::parse($journey->permit_cost_per_traveler_egp)],
            'meal_cost' => ['meal_cost_per_traveler_egp', Egp::parse($journey->meal_cost_per_traveler_egp)],
            'markup' => [$markupColumn, Money::parse($journey->{$markupColumn})],
        ];

        $missing = [];
        $resolved = [];

        foreach ($values as $key => [$column, $value]) {
            if ($value === null) {
                $missing[] = $column;

                continue;
            }

            $resolved[$key] = $value;
        }

        if ($missing !== []) {
            throw JourneyBookingException::journeyPricingNotConfigured($missing);
        }

        return $resolved;
    }

    /**
     * The configured rate, or a refusal. Never a default: see
     * JourneyPricingSetting.
     */
    private function exchangeRate(): string
    {
        $rate = JourneyPricingSetting::egpPerUsd();

        if ($rate === null) {
            throw JourneyBookingException::exchangeRateNotConfigured();
        }

        return $rate;
    }

    private function previewPrice(Journey $journey, JourneyBookingType $type, int $size, ?string $rate): ?JourneyOperatingPrice
    {
        try {
            return $rate === null ? null : $this->priceAtRate($journey, $type, $size, $rate);
        } catch (JourneyBookingException) {
            return null;
        }
    }

    private function markupColumn(JourneyBookingType $bookingType): string
    {
        return $bookingType === JourneyBookingType::Private
            ? 'private_markup_percentage'
            : 'group_markup_percentage';
    }
}
