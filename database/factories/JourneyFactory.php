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
}
