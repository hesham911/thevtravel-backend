<?php

namespace Database\Factories;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Enums\Transportation\TripType;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Support\Transportation\BookingReference;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportationBooking>
 */
class TransportationBookingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $pickupAt = now()->addDays(fake()->numberBetween(2, 30))->setTime(fake()->numberBetween(6, 20), 0);

        return [
            'reference' => BookingReference::generate(),
            'status' => TransportationBookingStatus::Pending,

            'customer_full_name' => fake()->name(),
            'customer_phone_country_code' => '+20',
            'customer_phone_number' => '10'.fake()->numerify('########'),
            'customer_phone_e164' => '+2010'.fake()->numerify('########'),
            'customer_email' => fake()->safeEmail(),
            'customer_notes' => null,

            'pickup_location' => fake()->streetAddress(),
            'dropoff_location' => fake()->streetAddress(),
            'address_details' => null,
            'pickup_at' => $pickupAt,
            'trip_type' => TripType::OneWay,
            'return_at' => null,
            'return_dropoff_location' => null,
            'driver_waiting_requested' => false,
            'estimated_waiting_minutes' => null,

            'adults_count' => fake()->numberBetween(1, 3),
            'children_count' => 0,
            'young_children_count' => 0,
            'luggage_count' => fake()->numberBetween(0, 3),

            'confirmed_price_usd' => null,
            'price_currency' => 'USD',
            'driver_id' => null,
            'admin_notes' => null,
        ];
    }

    public function returnTrip(): static
    {
        return $this->state(fn (array $attributes): array => [
            'trip_type' => TripType::Return,
            'return_at' => $attributes['pickup_at']->copy()->addHours(6),
        ]);
    }

    /** A wait-and-return job: the car is held for the whole window. */
    public function waiting(int $minutes = 90): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver_waiting_requested' => true,
            'estimated_waiting_minutes' => $minutes,
        ]);
    }

    public function inReview(?Admin $admin = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TransportationBookingStatus::InReview,
            'in_review_at' => now(),
            'reviewed_by_admin_id' => $admin?->getKey(),
        ]);
    }

    public function confirmed(float $price = 45.00): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TransportationBookingStatus::Confirmed,
            'confirmed_price_usd' => $price,
            'confirmed_at' => now(),
        ]);
    }

    public function assignedTo(Driver $driver): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver_id' => $driver->getKey(),
        ]);
    }

    /**
     * A finished trip. `completed_driver_id` is set alongside the status
     * because that is the invariant the real completion action establishes —
     * a completed booking always names the driver who ran it.
     */
    public function completed(?Driver $driver = null): static
    {
        return $this->state(function (array $attributes) use ($driver): array {
            $driver ??= Driver::factory()->create();

            return [
                'status' => TransportationBookingStatus::Completed,
                'confirmed_price_usd' => $attributes['confirmed_price_usd'] ?? 45.00,
                'confirmed_at' => $attributes['confirmed_at'] ?? now()->subDay(),
                'completed_at' => now(),
                'driver_id' => $driver->getKey(),
                'completed_driver_id' => $driver->getKey(),
            ];
        });
    }

    public function cancelled(string $reason = 'Customer changed plans.'): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => TransportationBookingStatus::Cancelled,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ]);
    }

    /** A pickup at a given moment — for the scheduling-conflict checks. */
    public function pickupAt(string $dateTime): static
    {
        return $this->state(fn (array $attributes): array => [
            'pickup_at' => $dateTime,
        ]);
    }
}
