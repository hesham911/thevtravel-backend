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

    /** A journey with no price at all — the site shows "Price on request". */
    public function withoutPrice(): static
    {
        return $this->state(fn (array $attributes): array => ['base_adult_price' => null]);
    }

    /**
     * Fully configured for the cost-based model, using the worked Luxor
     * figures: 2 500 EGP permits and 500 EGP lunch per traveller, a 6 000
     * EGP private car, a 9 000 EGP microbus and a 3 000 EGP guide, at 35%
     * Private and 25% Group markup.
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
            'permit_cost_per_traveler_egp' => '2500.00',
            'meal_cost_per_traveler_egp' => '500.00',
            'private_vehicle_cost_egp' => '6000.00',
            'microbus_cost_egp' => '9000.00',
            'minibus_cost_egp' => null,
            'guide_cost_egp' => '3000.00',
            'passenger_markups' => array_combine(range(1, 16), array_map(fn (int $count): string => $count <= 3 ? '35.00' : '25.00', range(1, 16))),
            'private_markup_percentage' => '35.00',
            'group_markup_percentage' => '25.00',
        ]);
    }

    /** Adds a priced minibus, so 9–16 traveller bookings become sellable. */
    public function withMinibus(string $cost = '14000.00'): static
    {
        return $this->state(fn (array $attributes): array => ['minibus_cost_egp' => $cost]);
    }
}
