<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Service>
 */
class ServiceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $titleEn = fake()->unique()->sentence(3);

        return [
            'service_category_id' => ServiceCategory::factory(),
            'title' => ['en' => $titleEn, 'ar' => fake()->sentence(3)],
            'description' => ['en' => fake()->sentence(15), 'ar' => fake()->sentence(15)],
            'features' => [
                'en' => [fake()->sentence(3), fake()->sentence(3), fake()->sentence(3)],
                'ar' => [fake()->sentence(3), fake()->sentence(3), fake()->sentence(3)],
            ],
            'cta_link' => null,
            'sort_order' => 0,
            'status' => ContentStatus::Published,
        ];
    }

    public function draft(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ContentStatus::Draft,
        ]);
    }
}
