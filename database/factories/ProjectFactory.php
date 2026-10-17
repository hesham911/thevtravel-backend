<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $titleEn = fake()->unique()->sentence(4);
        $clientName = fake()->unique()->company();

        return [
            'client_name' => $clientName,
            'slug' => Str::slug($clientName),
            'title' => ['en' => $titleEn, 'ar' => fake()->sentence(4)],
            'description' => ['en' => fake()->sentence(20), 'ar' => fake()->sentence(20)],
            'external_url' => null,
            'is_featured' => false,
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

    public function featured(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_featured' => true,
        ]);
    }
}
