<?php

namespace App\Services\Journeys;

use App\DTOs\Journeys\JourneyOperatingPrice;
use App\Enums\AgeBand;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Support\Pricing\AgeBandPricing;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;

/**
 * Owner-configured costs and exact passenger-count markups.
 * BCMath intermediates use eight decimals. Round the full-price unit up
 * to whole USD, then multiply that rounded unit for reconcilable booking revenue.
 */
class JourneyCostPricing
{
    /**
     * The adult selling price for a party of this size and type.
     *
     * @param  list<string>|string|null  $selectedOptions  the optional extras
     *                                                     the customer chose
     *
     * @throws JourneyBookingException when the party size does not suit the
     *                                 type, or the journey or the rate is
     *                                 not fully configured for it
     */
    public function price(Journey $journey, JourneyBookingType $bookingType, int $travelerCount, array|string|null $selectedOptions = null, ?int $adults = null, int $eligibleChildren = 0, bool $indicative = true): JourneyOperatingPrice
    {
        return $this->priceAtRate($journey, $bookingType, $travelerCount, $this->exchangeRate(), $selectedOptions, $adults, $eligibleChildren, $indicative);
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
        array|string|null $selectedOptions = null,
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
        $inputs = $this->inputs($journey, $bookingType, $vehicle, $travelerCount);

        // ── Operating cost, in the currency the suppliers are paid ───────
        $fixedEgp = Egp::add($inputs['vehicle_cost'], $inputs['guide_cost']);
        $variableEgp = Egp::times(
            Egp::add($inputs['permit_cost'], $inputs['meal_cost']),
            $travelerCount,
        );
        $extraLines = app(JourneyExtras::class)->lines($journey, $travelerCount, $adults ?? $travelerCount, $eligibleChildren, $selectedOptions, $indicative);
        $optionCost = '0.00';
        foreach ($extraLines as &$line) {
            if ($line['selected_option'] ?? false) {
                $optionCost = Egp::add($optionCost, $line['total_egp']);
                $line['full_price_total_usd'] = Money::of(bcmul((string) $line['selling_price_usd'], (string) $line['quantity'], Egp::WORKING_SCALE));
                $line['selling_total_usd'] = $line['basis'] === 'per_traveler'
                    ? Money::add(
                        Money::of(bcmul((string) $line['selling_price_usd'], (string) ($adults ?? $travelerCount), Egp::WORKING_SCALE)),
                        Money::of(bcmul(AgeBandPricing::priceForBand($line['selling_price_usd'], AgeBand::Child), (string) $eligibleChildren, Egp::WORKING_SCALE)),
                    )
                    : $line['full_price_total_usd'];
            }
            if (in_array($line['basis'], ['per_booking', 'per_departure'], true)) {
                $fixedEgp = Egp::add($fixedEgp, $line['total_egp']);
            } else {
                $variableEgp = Egp::add($variableEgp, $line['total_egp']);
            }
        }
        unset($line);
        $totalEgp = Egp::add($fixedEgp, $variableEgp);

        // ── Selling price, in the currency the customer pays ─────────────
        // One division, one markup, one rounding — in that order.
        $costUsdWide = Egp::toUsd($totalEgp, $rate);
        $sellingUsdWide = Egp::applyMarkup(Egp::toUsd(bcsub($totalEgp, $optionCost, 2), $rate), $inputs['markup']);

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
            baseSellingTotalUsd: Money::add(Money::of(bcmul($adultPrice, (string) $travelerCount, Money::SCALE)), ...array_column($extraLines, 'full_price_total_usd')),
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
        } catch (JourneyBookingException|\InvalidArgumentException) {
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
            'passenger_markups.'.$travelerCount => $journey->passenger_markups[$travelerCount] ?? null,
        ];

        if ($journey->operating_cost_items !== null) {
            unset($required['permit_cost_per_traveler_egp'], $required['meal_cost_per_traveler_egp'], $required['guide_cost_egp']);
        }
        $missing = [];

        foreach ($required as $field => $value) {
            if ($value === null || $value === '' || ! is_numeric($value) || bccomp((string) $value, '0', 8) < 0) {
                $missing[] = $field;
            }
        }

        foreach (array_merge($journey->operating_cost_items ?? [], $journey->expense_components ?? []) as $item) {
            if (($item['enabled'] ?? false) && in_array($item['applicability'] ?? 'both', ['both', $bookingType->value], true)
                && (! isset($item['cost_egp']) || ! is_numeric($item['cost_egp']) || bccomp((string) $item['cost_egp'], '0', 8) < 0)) {
                $missing[] = $item['label'][app()->getLocale()] ?? $item['label']['en'] ?? $item['key'];
            }
        }

        // A journey that insists on an extra needs at least one that can
        // actually be offered — priced on both sides. Named here so the
        // preview says so in the owner's words instead of showing a row
        // that is unavailable for no stated reason.
        if ($journey->option_required
            && ! collect($journey->booking_options ?? [])->contains(fn (array $option): bool => ($option['enabled'] ?? false)
                && Egp::parse($option['cost_egp'] ?? null) !== null
                && Money::parse($option['selling_price_usd'] ?? null) !== null)) {
            $missing[] = 'selected_options';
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

    /** @return array{travelers: int, booking_type: string}|null */
    public function startingContext(Journey $journey): ?array
    {
        $lowest = null;
        foreach ($this->bookableSizes($journey) as $price) {
            if ($lowest === null || Money::compare($price->adultPriceUsd, $lowest->adultPriceUsd) < 0) {
                $lowest = $price;
            }
        }

        return $lowest === null ? null : ['travelers' => $lowest->travelerCount, 'booking_type' => $lowest->bookingType->value];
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
                if ($size > 12) {
                    continue;
                }
                try {
                    $priced[] = $this->priceAtRate($journey, $bookingType, $size, $rate);
                } catch (JourneyBookingException|\InvalidArgumentException) {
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
                if ($size > 12) {
                    continue;
                }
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
    private function inputs(Journey $journey, JourneyBookingType $bookingType, VehicleCategory $vehicle, int $travelerCount): array
    {
        $markupColumn = 'passenger_markups.'.$travelerCount;

        $values = [
            'vehicle_cost' => [$vehicle->costColumn(), Egp::parse($journey->{$vehicle->costColumn()})],
            'guide_cost' => ['guide_cost_egp', Egp::parse($journey->guide_cost_egp)],
            'permit_cost' => ['permit_cost_per_traveler_egp', Egp::parse($journey->permit_cost_per_traveler_egp)],
            'meal_cost' => ['meal_cost_per_traveler_egp', Egp::parse($journey->meal_cost_per_traveler_egp)],
            'markup' => [$markupColumn, Money::parse($journey->passenger_markups[$travelerCount] ?? null)],
        ];

        if ($journey->operating_cost_items !== null) {
            foreach (['guide_cost', 'permit_cost', 'meal_cost'] as $key) {
                $values[$key][1] = '0.00';
            }
        }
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
        } catch (JourneyBookingException|\InvalidArgumentException) {
            return null;
        }
    }
}
