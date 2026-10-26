<?php

namespace Database\Factories;

use App\Models\Journey;
use App\Models\JourneyGalleryImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyGalleryImage>
 */
class JourneyGalleryImageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journey_id' => Journey::factory(),
            'alt' => ['en' => fake()->sentence(5)],
            'sort_order' => 0,
        ];
    }
}
