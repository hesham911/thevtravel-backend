<?php

namespace Database\Factories;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Models\Journey;
use App\Models\JourneyDeparture;
use App\Support\Journeys\JourneyDepartureReference;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyDeparture>
 */
class JourneyDepartureFactory extends Factory
{
    protected $model = JourneyDeparture::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => JourneyDepartureReference::generate(),
            'status' => JourneyDepartureStatus::Planned,
            'journey_id' => Journey::factory()->withOperatingCosts(),
            'departure_date' => now()->addDays(14)->toDateString(),
            // No vehicle: a departure with no bookings has no party to size
            // one for, and the real create action leaves it null too.
            'vehicle_category' => null,
        ];
    }

    public function confirmed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyDepartureStatus::Confirmed,
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyDepartureStatus::Cancelled,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyDepartureStatus::Completed,
        ]);
    }

    public function on(string $date): static
    {
        return $this->state(fn (array $attributes): array => ['departure_date' => $date]);
    }
}
