<?php

namespace Database\Factories;

use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyCustomerCollection>
 */
class JourneyCustomerCollectionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journey_booking_id' => JourneyBooking::factory()->completed(),
            'driver_id' => Driver::factory(),
            'amount' => '3200.00',
            'currency' => 'USD',
            'collected_at' => now()->subDay(),
            'notes' => null,
        ];
    }
}
