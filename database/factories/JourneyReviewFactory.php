<?php

namespace Database\Factories;

use App\Enums\Journeys\JourneyReviewStatus;
use App\Models\JourneyBooking;
use App\Models\JourneyReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyReview>
 */
class JourneyReviewFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $booking = JourneyBooking::factory();

        return [
            'journey_booking_id' => $booking,
            'journey_id' => fn (array $attributes): int => JourneyBooking::query()
                ->findOrFail($attributes['journey_booking_id'])->journey_id,
            'rating' => fake()->numberBetween(4, 5),
            'comment' => fake()->paragraph(),
            'submitted_at' => now()->subDay(),
            'submitted_locale' => 'en',
            'display_name' => 'Sarah M.',
            'photo_publication_consent_at' => null,
            'status' => JourneyReviewStatus::Pending,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyReviewStatus::Published,
            'published_at' => now()->subHours(2),
            'moderated_at' => now()->subHours(2),
        ]);
    }

    public function rejected(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyReviewStatus::Rejected,
            'moderated_at' => now(),
        ]);
    }

    public function withPhotoConsent(): static
    {
        return $this->state(fn (array $attributes): array => [
            'photo_publication_consent_at' => now()->subDay(),
        ]);
    }
}
