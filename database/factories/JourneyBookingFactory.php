<?php

namespace Database\Factories;

use App\Enums\Journeys\DriverCompensationType;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\TourGuide;
use App\Support\Journeys\JourneyBookingReference;
use App\Support\Journeys\ReviewToken;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyBooking>
 */
class JourneyBookingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $travelDate = now()->addDays(fake()->numberBetween(5, 40))->toDateString();
        $adults = fake()->numberBetween(1, 4);
        $adultPrice = '3200.00';
        $total = bcmul($adultPrice, (string) $adults, 2);

        return [
            'reference' => JourneyBookingReference::generate(),
            'status' => JourneyBookingStatus::Pending,
            'source' => JourneyBooking::SOURCE_PUBLIC,
            'journey_id' => Journey::factory(),

            'customer_full_name' => fake()->name(),
            'customer_phone_country_code' => '+20',
            'customer_phone_number' => '10'.fake()->numerify('########'),
            'customer_phone_e164' => '+2010'.fake()->numerify('########'),
            'customer_email' => fake()->safeEmail(),
            'customer_notes' => null,

            'requested_travel_date' => $travelDate,
            'travel_date' => $travelDate,
            'adults_count' => $adults,
            'children_count' => 0,

            'original_price_amount' => $total,
            'original_base_adult_price' => $adultPrice,
            'original_priced_for_date' => $travelDate,
            'original_price_breakdown' => [
                'currency' => 'USD',
                'base_adult_price' => $adultPrice,
                'priced_for_date' => $travelDate,
                'adults_count' => $adults,
                'lines' => [[
                    'band' => 'adult',
                    'quantity' => $adults,
                    'unit_price' => $adultPrice,
                    'amount' => $total,
                ]],
                'policy' => [],
                'total' => $total,
            ],
            'currency' => 'USD',

            'review_token' => ReviewToken::generate(),
        ];
    }

    /** Priced, crewed and agreed — ready for the confirming action. */
    public function readyToConfirm(): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver_id' => Driver::factory(),
            'tour_guide_id' => TourGuide::factory(),
            'tour_guide_fee_amount' => '600.00',
            'driver_compensation_type' => DriverCompensationType::Fixed,
            'driver_compensation_amount' => '400.00',
        ]);
    }

    public function confirmed(): static
    {
        return $this->readyToConfirm()->state(fn (array $attributes): array => [
            'status' => JourneyBookingStatus::Confirmed,
            'final_price_amount' => $attributes['original_price_amount'],
            'confirmed_at' => now()->subDay(),
        ]);
    }

    /** Performed, with the driver and their earning frozen onto it. */
    public function completed(): static
    {
        return $this->confirmed()->state(fn (array $attributes): array => [
            'status' => JourneyBookingStatus::Completed,
            'completed_at' => now()->subHours(6),
            'completed_driver_id' => $attributes['driver_id'] ?? Driver::factory(),
            'driver_compensation_earned_amount' => $attributes['driver_compensation_amount'] ?? '400.00',
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyBookingStatus::Cancelled,
            'cancelled_at' => now(),
            'cancellation_reason' => 'Customer changed their plans.',
            'cancelled_with_free_notice' => true,
        ]);
    }

    public function travellingOn(string $date): static
    {
        return $this->state(fn (array $attributes): array => [
            'requested_travel_date' => $date,
            'travel_date' => $date,
            'original_priced_for_date' => $date,
        ]);
    }

    /** A journey nobody has priced: "price on request" in the catalogue. */
    public function priceOnRequest(): static
    {
        return $this->state(fn (array $attributes): array => [
            'original_price_amount' => null,
            'original_base_adult_price' => null,
            'final_price_amount' => null,
        ]);
    }
}
