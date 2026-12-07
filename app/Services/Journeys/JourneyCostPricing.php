<?php

namespace App\Services\Journeys;

use App\DTOs\Journeys\JourneyOperatingPrice;
use App\Enums\AgeBand;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Support\Localization\LocalizedText;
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
     * The largest party this module prices automatically.
     *
     * It is the capacity of the biggest vehicle the fleet prices a journey
     * for on the configuration form, and it was a bare `12` repeated in six
     * files — the two loops below, the booking quote, the stored snapshot,
     * the catalogue's SQL and the public journey payload. Named here rather
     * than changed: the value is exactly what it has always been, and a
     * party above it is priced on request as it always has been.
     *
     * It is NOT the ceiling a party may be sold or recorded at. Those are
     * different numbers, in different places, for different reasons:
     *
     *   12  this constant — the largest party priced automatically.
     *   16  config('journeys.party.group_max') — the fleet's own ceiling,
     *       enforced by JourneyBookingType::accepts() and vehicleFor().
     *   255 JourneyBookingType::maxRequestTravelers() — what the request
     *       columns can store, so a larger enquiry can still be recorded.
     */
    public const AUTO_PRICED_MAX_PARTY = 12;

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
        $inputs = $this->inputs($journey, $vehicle, $travelerCount);

        // ── Operating cost, in the currency the suppliers are paid ───────
        // The vehicle is the one cost that is still a column of its own: a
        // party's size decides which of the three it travels in, and merged
        // departures share exactly one. Every other operating expense —
        // guide, permits, lunches, tickets — is a configured row, counted on
        // the basis the owner gave it.
        $fixedEgp = $inputs['vehicle_cost'];
        $variableEgp = Egp::ZERO;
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
            $vehicle->costColumn() => $journey->{$vehicle->costColumn()},
            'passenger_markups.'.$travelerCount => $journey->passenger_markups[$travelerCount] ?? null,
        ];

        $missing = [];

        foreach ($required as $field => $value) {
            if ($value === null || $value === '' || ! is_numeric($value) || bccomp((string) $value, '0', 8) < 0) {
                $missing[] = $field;
            }
        }

        $extras = app(JourneyExtras::class);

        foreach ($extras->mandatoryItems($journey) as $item) {
            if (($item['enabled'] ?? false) && in_array($item['applicability'] ?? 'both', ['both', $bookingType->value], true)
                && (! isset($item['cost_egp']) || ! is_numeric($item['cost_egp']) || bccomp((string) $item['cost_egp'], '0', 8) < 0)) {
                // The row's own name, in the language the panel is in. An
                // expense the owner has only just added has a label key
                // that EXISTS and is blank, which `??` does not fall
                // through — so an unnamed row used to contribute an empty
                // string and the preview rendered a separator with nothing
                // after it. Named explicitly instead; the stable key is
                // never shown, because the owner has never seen one.
                $missing[] = LocalizedText::pick($item['label'] ?? null)
                    ?? __('journey_setup.unnamed_expense');
            }
        }

        // A journey that insists on an extra needs at least one that can
        // actually be offered — priced on both sides. Named here so the
        // preview says so in the owner's words instead of showing a row
        // that is unavailable for no stated reason.
        if ($journey->option_required
            && ! collect($extras->optionalItems($journey))->contains(fn (array $option): bool => ($option['enabled'] ?? false)
                && Egp::parse($option['cost_egp'] ?? null) !== null
                && Money::parse($option['selling_price_usd'] ?? null) !== null)) {
            $missing[] = 'selected_options';
        }

        if (($rate ?? JourneyPricingSetting::egpPerUsd()) === null) {
            $missing[] = 'egp_per_usd';
        }

        // The commercial requirements the price itself refuses on. Without
        // them the preview shows a blank price beside an empty list of
        // reasons — a row that is unavailable for no stated cause, which is
        // the one thing a configuration screen must never do.
        return array_merge($missing, app(JourneyPublication::class)->commercialBlockers($journey));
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
                if ($size > self::AUTO_PRICED_MAX_PARTY) {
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
                if ($size > self::AUTO_PRICED_MAX_PARTY) {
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
     * @return array{vehicle_cost: string, markup: string}
     */
    private function inputs(Journey $journey, VehicleCategory $vehicle, int $travelerCount): array
    {
        $markupColumn = 'passenger_markups.'.$travelerCount;

        $values = [
            'vehicle_cost' => [$vehicle->costColumn(), Egp::parse($journey->{$vehicle->costColumn()})],
            'markup' => [$markupColumn, Money::parse($journey->passenger_markups[$travelerCount] ?? null)],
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
        } catch (JourneyBookingException|\InvalidArgumentException) {
            return null;
        }
    }
}
