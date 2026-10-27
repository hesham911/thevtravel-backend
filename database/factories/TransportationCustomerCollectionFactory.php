<?php

namespace Database\Factories;

use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationCustomerCollection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportationCustomerCollection>
 */
class TransportationCustomerCollectionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'transportation_booking_id' => TransportationBooking::factory(),
            'driver_id' => Driver::factory(),
            'amount_usd' => '45.00',
            'currency' => 'USD',
            'collected_at' => now(),
            'recorded_by_admin_id' => null,
            'notes' => null,
        ];
    }

    /**
     * A collection for a booking, matching its agreed fare and attributed to
     * the driver who ran or is running it — the invariant the real action
     * establishes.
     */
    public function forBooking(TransportationBooking $booking, ?Driver $driver = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'transportation_booking_id' => $booking->getKey(),
            'driver_id' => $driver?->getKey() ?? $booking->collectingDriverId(),
            'amount_usd' => $booking->confirmed_price_usd,
        ]);
    }

    public function collectedAt(string $dateTime): static
    {
        return $this->state(fn (array $attributes): array => [
            'collected_at' => $dateTime,
        ]);
    }
}
