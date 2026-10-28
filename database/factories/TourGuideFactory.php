<?php

namespace Database\Factories;

use App\Models\TourGuide;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TourGuide>
 */
class TourGuideFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'phone_number' => '+2010'.fake()->numerify('########'),
            'whatsapp_number' => null,
            'email' => fake()->unique()->safeEmail(),
            'languages' => fake()->randomElements(['en', 'fr', 'de', 'ru', 'zh'], 2),
            'is_active' => true,
            'internal_notes' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'is_active' => false,
        ]);
    }

    /** @param  list<string>  $languages */
    public function speaking(array $languages): static
    {
        return $this->state(fn (array $attributes): array => [
            'languages' => $languages,
        ]);
    }
}
