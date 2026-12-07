<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\Journey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Journey>
 */
class JourneyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = Str::title(fake()->unique()->words(3, true));

        return [
            'slug' => Str::slug($title).'-'.fake()->unique()->numberBetween(1, 99999),
            'title' => ['en' => $title],
            'short_description' => ['en' => fake()->sentence(12)],
            'duration_label' => ['en' => '4 hours'],
            'location_label' => ['en' => 'Luxor, Egypt'],
            'group_label' => ['en' => 'Private for you and your companions'],
            'image_alt' => ['en' => $title],
            'country_code' => 'EG',
            'base_adult_price' => fake()->numberBetween(900, 7800).'.00',
            'currency' => 'USD',
            'guide_languages' => ['en'],
            'tags' => [['en' => 'Private journey']],
            'sort_order' => 0,
            'status' => ContentStatus::Published,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ContentStatus::Draft,
            'published_at' => null,
        ]);
    }

    public function featured(int $sortOrder = 0): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_featured' => true,
            'featured_sort_order' => $sortOrder,
        ]);
    }

    /**
     * A journey with no price at all — the site shows "Price on request".
     *
     * Expressed as what it now is: no operating costs and no markup, so
     * nothing can derive a price. There is no catalogue price column to null
     * any more, because a stored price set nothing.
     */
    public function withoutPrice(): static
    {
        return $this->state(fn (array $attributes): array => [
            'base_adult_price' => null,
            'private_vehicle_cost_egp' => null,
            'microbus_cost_egp' => null,
            'minibus_cost_egp' => null,
            'operating_cost_items' => [],
            'booking_options' => [],
            'passenger_markups' => [],
            'guide_service_item_key' => null,
        ]);
    }

    /**
     * Fully configured for the cost-based model, using the worked Luxor
     * figures: a 6 000 EGP private car and a 9 000 EGP microbus, with
     * 2 500 EGP permits and 500 EGP lunch per traveller and a 3 000 EGP
     * guide per departure as configured expense rows, at 35% Private and
     * 25% Group markup.
     *
     * The three non-vehicle costs are rows rather than columns because that
     * is the only representation there is: a journey's operating expenses
     * are whatever its owner configured, each on its own basis. The guide is
     * per departure, so a merged departure buys one.
     *
     * The minibus is deliberately LEFT UNPRICED, because that is the real
     * state of the operation: no minibus has been quoted yet, so a 9–16
     * traveller booking is refused rather than costed from the microbus.
     * Tests that need the larger vehicle call withMinibus() explicitly,
     * which keeps "what happens when a cost is missing" the default case
     * rather than an exception somebody has to remember to construct.
     */
    public function withOperatingCosts(): static
    {
        return $this->state(fn (array $attributes): array => [
            'private_vehicle_cost_egp' => '6000.00',
            'microbus_cost_egp' => '9000.00',
            'minibus_cost_egp' => null,
            'operating_cost_items' => [
                self::expense('item_permits', 'Attraction permits', '2500.00', 'per_traveler'),
                self::expense('item_meals', 'Lunch', '500.00', 'per_traveler'),
                self::expense('item_guide', 'Tour guide', '3000.00', 'per_departure'),
            ],
            // This journey includes a guide, and says which of its own
            // expenses that guide's service is. Without this the journey
            // runs with a driver alone: no guide is assignable, no guide fee
            // is owed and none is missing. The association is the row's
            // stable key and never its name — 'Tour guide' is 'مرشد' in
            // Arabic and may be renamed tomorrow.
            'guide_service_item_key' => 'item_guide',
            'passenger_markups' => array_combine(range(1, 16), array_map(fn (int $count): string => $count <= 3 ? '35.00' : '25.00', range(1, 16))),
            'private_markup_percentage' => '35.00',
            'group_markup_percentage' => '25.00',
        ]);
    }

    /**
     * One configured operating expense, in the shape JourneyExtras reads.
     *
     * The key is given rather than generated so a test can change this
     * expense's cost later and watch the consequence — which is what a
     * stable key is for.
     *
     * @return array<string, mixed>
     */
    public static function expense(string $key, string $label, ?string $costEgp, string $basis = 'per_traveler'): array
    {
        return [
            'key' => $key,
            'label' => ['en' => $label],
            'cost_egp' => $costEgp,
            'basis' => $basis,
            'applicability' => 'both',
            'enabled' => true,
        ];
    }

    /**
     * A journey that runs with a driver alone.
     *
     * No guide expense and no guide service, so its departures owe no guide
     * fee, cannot have a guide assigned, and complete with a financial
     * report that is genuinely finished rather than one waiting forever for
     * a fee nobody will agree.
     */
    public function withoutGuideService(): static
    {
        return $this->state(fn (array $attributes): array => [
            'operating_cost_items' => array_values(array_filter(
                $attributes['operating_cost_items'] ?? [],
                fn (array $item): bool => ($item['key'] ?? null) !== 'item_guide',
            )),
            'guide_service_item_key' => null,
        ]);
    }

    /**
     * A journey whose guide is an extra the customer may add.
     *
     * The same stable key, moved from the mandatory list to the options: it
     * is which list the row is in that decides whether every departure gets
     * a guide or only the ones somebody chose it on.
     */
    public function withOptionalGuideService(string $sellingPriceUsd = '40.00'): static
    {
        return $this->state(fn (array $attributes): array => [
            'operating_cost_items' => array_values(array_filter(
                $attributes['operating_cost_items'] ?? [],
                fn (array $item): bool => ($item['key'] ?? null) !== 'item_guide',
            )),
            'booking_options' => [
                [
                    ...self::expense('item_guide', 'Tour guide', '3000.00', 'per_departure'),
                    'selling_price_usd' => $sellingPriceUsd,
                ],
            ],
            'guide_service_item_key' => 'item_guide',
        ]);
    }

    /** Adds a priced minibus, so 9–16 traveller bookings become sellable. */
    public function withMinibus(string $cost = '14000.00'): static
    {
        return $this->state(fn (array $attributes): array => ['minibus_cost_egp' => $cost]);
    }
}
