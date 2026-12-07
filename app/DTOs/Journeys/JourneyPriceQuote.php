<?php

namespace App\DTOs\Journeys;

use App\Enums\AgeBand;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Services\Journeys\JourneyCostPricing;
use App\Support\Pricing\AgeBandPricing;
use App\Support\Transportation\Money;

/**
 * What a journey costs for one party on one date, as the backend calculates
 * it — the only authority on price anywhere in the system.
 *
 * Carries the lines it was built from, not just a total, so the figure can
 * be explained to a customer on the phone and stored as the immutable
 * snapshot on the booking without being recomputed later.
 *
 * Two prices, two jobs
 * --------------------
 * `operating` is the reference calculation: what the day costs to run for
 * this party and the adult price that covers it, as if every traveller paid
 * full fare. `total` is what this particular party owes — the approved age
 * policy applied to that adult price, so a seven-year-old pays half and a
 * two-year-old pays nothing while the van, the guide and four lunches are
 * all still bought. The difference between them is a real discount the
 * operation grants, and both figures are kept so it is visible rather than
 * averaged away.
 *
 * `operating` is null only for a booking priced by the old per-person
 * catalogue model, which is history and is never recalculated.
 *
 * `total` is null when the journey carries no price at all ("price on
 * request"). Null rather than zero: a journey nobody has priced is not a
 * free journey.
 *
 * `currency` is always USD — the single currency the business sells in. The
 * operating costs behind it are EGP and never leave this object's snapshot.
 */
final class JourneyPriceQuote
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $policy
     * @param  list<array{age: int, date_of_birth: string|null, age_source: string, age_band: string, price_amount: string|null, position: int}>  $children
     * @param  list<string>  $requestedExtras
     */
    public function __construct(
        public readonly ?string $total,
        public readonly string $currency,
        public readonly ?string $baseAdultPrice,
        public readonly string $pricedForDate,
        public readonly int $adultsCount,
        public readonly array $lines,
        public readonly array $policy,
        public readonly array $children,
        public readonly ?JourneyBookingType $bookingType = null,
        public readonly int $travelerCount = 0,
        public readonly ?JourneyOperatingPrice $operating = null,
        public readonly array $requestedExtras = [],
    ) {}

    public function isPriceOnRequest(): bool
    {
        return $this->total === null;
    }

    public function vehicle(): ?VehicleCategory
    {
        return $this->operating?->vehicle;
    }

    /**
     * What this party was spared by the age policy: the all-adult revenue at
     * the quoted adult price, less what they actually owe.
     *
     * Reported rather than buried, because it is the figure that explains a
     * loss-making booking: four travellers of whom two are infants pay for
     * two and cost for four.
     */
    public function ageDiscountTotal(): ?string
    {
        if ($this->operating === null || $this->total === null) {
            return null;
        }

        return Money::subtract($this->operating->allAdultRevenueUsd(), $this->total);
    }

    /** What the operation keeps on this booking, after the age discount. */
    public function profit(): ?string
    {
        return $this->operating?->profitOnRevenue($this->total);
    }

    /**
     * Whether this traveller mix fails to cover the day's cost.
     *
     * A warning, never an adjustment. The price is what the customer was
     * quoted and the discount is one the operation chose to grant; silently
     * raising the price to protect the margin would mean quoting a figure
     * the age policy says is wrong.
     */
    public function isLossMaking(): bool
    {
        return $this->operating !== null
            && $this->total !== null
            && $this->operating->isLossMaking($this->total);
    }

    /**
     * The per-band price list for this quote: what one traveller of each
     * band pays at this party's adult price.
     *
     * @return list<array{band: string, min_age: int, max_age: int|null, multiplier: string, price: ?string}>
     */
    public function pricedBands(): array
    {
        return AgeBandPricing::pricedBands($this->baseAdultPrice);
    }

    /**
     * The snapshot stored on the booking: everything a reader needs to see
     * how the total was arrived at, long after the journey's own costs and
     * the exchange rate have moved on.
     *
     * The cost side is included in full — the vehicle, the guide, the
     * per-head lines, the rate and the markup that were in force. That is
     * what makes "changing a cost affects new quotes only" a property of the
     * schema rather than a promise.
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        $snapshot = [
            'selected_options' => $this->selectedOptionKeys(),
            // Kept beside the list for the readers that predate multiple
            // extras. First chosen, or null — never a silent truncation of
            // a total, which is always the sum of the list.
            'selected_option' => $this->selectedOptionKeys()[0] ?? null,
            'currency' => $this->currency,
            'base_adult_price' => $this->baseAdultPrice,
            'priced_for_date' => $this->pricedForDate,
            'adults_count' => $this->adultsCount,
            'lines' => $this->lines,
            'policy' => $this->policy,
            'total' => $this->total,
        ];

        if (collect($this->lines)->contains('age_source', 'category_count')) {
            $snapshot['category_counts'] = [
                'children' => collect($this->lines)->where('age_source', 'category_count')->where('band', AgeBand::Child->value)->sum('quantity'),
                'young_children' => collect($this->lines)->where('age_source', 'category_count')->where('band', AgeBand::Infant->value)->sum('quantity'),
            ];
        }

        if ($this->operating === null) {
            return $this->travelerCount <= JourneyCostPricing::AUTO_PRICED_MAX_PARTY ? $snapshot : [
                ...$snapshot,
                'booking_type' => $this->bookingType?->value,
                'traveler_count' => $this->travelerCount,
                'pricing_pending_reason' => 'manual_group_pricing',
            ];
        }

        return [
            ...$snapshot,
            'booking_type' => $this->bookingType?->value,
            'traveler_count' => $this->travelerCount,
            'cost_model' => $this->operating->toSnapshot(),
            'age_discount_total' => $this->ageDiscountTotal(),
            'all_adult_revenue' => $this->operating->allAdultRevenueUsd(),
            'profit' => $this->profit(),
            'loss_making' => $this->isLossMaking(),
        ];
    }

    /**
     * The same figures shaped for the public API, so a booking form can show
     * a customer what the backend worked out before they submit.
     *
     * Operating costs, the markup and the exchange rate are deliberately
     * absent. A customer is entitled to their price and to how their party
     * was counted; what the operation pays its suppliers and what it adds on
     * top is not part of the sale.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'total' => $this->total,
            'selected_options' => $this->selectedOptionKeys(),
            'selected_option' => $this->selectedOptionKeys()[0] ?? null,
            'currency' => $this->currency,
            // The adult fare this party was quoted. Still named
            // `base_adult_price` so existing consumers keep working; it is
            // now derived from the day's cost rather than typed into the
            // catalogue.
            'base_adult_price' => $this->baseAdultPrice,
            'adult_price' => $this->baseAdultPrice,
            'priced_for_date' => $this->pricedForDate,
            'price_on_request' => $this->isPriceOnRequest(),
            'booking_type' => $this->bookingType?->value,
            'traveler_count' => $this->travelerCount,
            'vehicle_category' => $this->vehicle()?->value,
            'lines' => $this->publicLines(),
            'age_policy' => array_map(
                fn (array $band): array => [
                    'band' => $band['band'] instanceof AgeBand ? $band['band']->value : $band['band'],
                    'min_age' => $band['min_age'],
                    'max_age' => $band['max_age'],
                    'multiplier' => $band['multiplier'],
                    'price' => $band['price'] ?? AgeBandPricing::priceForBand($this->baseAdultPrice, AgeBand::from(
                        $band['band'] instanceof AgeBand ? $band['band']->value : $band['band']
                    )),
                ],
                $this->policy,
            ),
        ];
    }

    /**
     * The optional extras this quote actually charges for, in stored order.
     *
     * @return list<string>
     */
    public function selectedOptionKeys(): array
    {
        if ($this->operating === null) {
            return $this->requestedExtras;
        }

        return array_values(array_map(
            fn (array $line): string => (string) $line['key'],
            array_filter(
                $this->operating?->extraLines ?? [],
                fn (array $line): bool => (bool) ($line['selected_option'] ?? false),
            ),
        ));
    }

    /**
     * The quote's lines with nothing in them a customer should not see. The
     * lines have only ever held bands, ages and prices, so this is a
     * deliberate pass-through rather than a filter — written as a method so
     * a cost line added to `lines` later cannot leak by default.
     *
     * @return list<array<string, mixed>>
     */
    private function publicLines(): array
    {
        return array_map(
            fn (array $line): array => array_intersect_key($line, array_flip([
                'band', 'age', 'age_source', 'quantity', 'unit_price', 'amount', 'key', 'label', 'age_band',
            ])),
            $this->lines,
        );
    }
}
