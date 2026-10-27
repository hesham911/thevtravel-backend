<?php

namespace Database\Factories;

use App\Models\Driver;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Driver>
 */
class DriverFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $capacity = fake()->randomElement([3, 4, 6, 7, 14]);

        return [
            'name' => fake()->name(),
            'phone_number' => '+2010'.fake()->numerify('########'),
            'whatsapp_number' => null,
            'car_type' => fake()->randomElement(['Sedan', 'SUV', 'Minivan', 'Minibus']),
            'car_make_model' => fake()->randomElement(['Toyota Corolla', 'Hyundai Elantra', 'Toyota Hiace', 'Kia Carnival']),
            'license_plate' => strtoupper(fake()->bothify('???-####')),
            'passenger_capacity' => $capacity,
            'luggage_capacity' => $capacity,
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

    /** A car with exactly this many seats — for the capacity warning. */
    public function seating(int $passengers): static
    {
        return $this->state(fn (array $attributes): array => [
            'passenger_capacity' => $passengers,
            'luggage_capacity' => $passengers,
        ]);
    }
}
