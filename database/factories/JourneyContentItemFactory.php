<?php

namespace Database\Factories;

use App\Enums\JourneyContentGroup;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyContentItem>
 */
class JourneyContentItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journey_id' => Journey::factory(),
            'group' => JourneyContentGroup::Feature,
            'icon' => 'sun',
            'title' => ['en' => fake()->words(3, true)],
            'description' => ['en' => fake()->sentence(10)],
            'sort_order' => 0,
        ];
    }

    public function group(JourneyContentGroup $group): static
    {
        return $this->state(fn (array $attributes): array => [
            'group' => $group,
            'time_label' => $group->usesTimeLabel() ? '07:00' : null,
        ]);
    }
}
