<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\TeamMember;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TeamMember>
 */
class TeamMemberFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => ['en' => fake()->name(), 'ar' => fake()->name()],
            'role' => ['en' => fake()->jobTitle(), 'ar' => fake()->jobTitle()],
            'social_links' => null,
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
