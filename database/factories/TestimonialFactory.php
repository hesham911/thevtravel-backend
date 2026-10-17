<?php

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Models\Testimonial;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Testimonial>
 */
class TestimonialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'author_name' => fake()->name(),
            'author_role' => ['en' => fake()->jobTitle(), 'ar' => fake()->jobTitle()],
            'review' => ['en' => fake()->sentence(20), 'ar' => fake()->sentence(20)],
            'rating' => 5,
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
