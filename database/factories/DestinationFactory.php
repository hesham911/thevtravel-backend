<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\Destination;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Destination>
 */
class DestinationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->city();

        return [
            'slug' => Str::slug($name).'-'.fake()->unique()->numberBetween(1, 99999),
            'name' => ['en' => $name],
            'image_alt' => ['en' => $name],
            'is_featured_on_home' => false,
            'home_sort_order' => 0,
            'sort_order' => 0,
            'status' => ContentStatus::Published,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes): array => ['status' => ContentStatus::Draft]);
    }

    public function featuredOnHome(int $sortOrder = 0): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_featured_on_home' => true,
            'home_sort_order' => $sortOrder,
        ]);
    }
}
