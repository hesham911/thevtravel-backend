<?php

namespace App\DTOs\Journeys;

use App\Enums\AgeBand;
use App\Support\Pricing\AgeBandPricing;

/**
 * What a journey costs for one party on one date, as the backend calculates
 * it — the only authority on price anywhere in the system.
 *
 * Carries the lines it was built from, not just a total, so the figure can
 * be explained to a customer on the phone and stored as the immutable
 * snapshot on the booking without being recomputed later.
 *
 * `total` is null when the journey carries no price at all ("price on
 * request"). Null rather than zero: a journey nobody has priced is not a
 * free journey.
 *
 * `currency` is always USD — the single currency the business books in. It
 * is carried so a stored quote says what its figures are, not so that two
 * quotes can differ.
 */
final class JourneyPriceQuote
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  list<array<string, mixed>>  $policy
     * @param  list<array{age: int, date_of_birth: string|null, age_source: string, age_band: string, price_amount: string|null, position: int}>  $children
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
    ) {}

    public function isPriceOnRequest(): bool
    {
        return $this->total === null;
    }

    /**
     * The snapshot stored on the booking: everything a reader needs to see
     * how the total was arrived at, long after the journey's own price has
     * moved on.
     *
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            'currency' => $this->currency,
            'base_adult_price' => $this->baseAdultPrice,
            'priced_for_date' => $this->pricedForDate,
            'adults_count' => $this->adultsCount,
            'lines' => $this->lines,
            'policy' => $this->policy,
            'total' => $this->total,
        ];
    }

    /**
     * The same figures shaped for the public API, so a booking form can show
     * a customer what the backend worked out before they submit.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'total' => $this->total,
            'currency' => $this->currency,
            'base_adult_price' => $this->baseAdultPrice,
            'priced_for_date' => $this->pricedForDate,
            'price_on_request' => $this->isPriceOnRequest(),
            'lines' => $this->lines,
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
}
