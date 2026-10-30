<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyReviewStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyReview;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A review written by an administrator rather than scanned in by a customer.
 *
 * The case this exists for: a journey that ran before the review system did,
 * or a customer who said their piece over the phone. Rather than a second
 * table of "testimonials" with its own publication rules, such a review is
 * an ordinary JourneyReview — same moderation, same public contract, same
 * Traveler Moments — distinguished only by `created_by_admin_id`.
 *
 * Two things it is careful about:
 *
 *   it never invents a booking.  `journey_booking_id` stays null unless the
 *                                caller names a real booking for this very
 *                                journey. A review with no booking is
 *                                therefore never verified, which is correct:
 *                                there is no record that the journey ran.
 *   it never auto-publishes.     The status is chosen by the administrator
 *                                writing it, defaulting to pending, so a
 *                                review reaches the site the same way every
 *                                other one does.
 */
class CreateAdminJourneyReview
{
    /**
     * @param  array{
     *     journey_id: int,
     *     display_name: string,
     *     rating: int,
     *     comment?: ?string,
     *     reviewed_at?: ?string,
     *     journey_booking_id?: ?int,
     *     status?: ?string
     * }  $attributes
     */
    public function handle(Admin $attributedTo, array $attributes): JourneyReview
    {
        if (! $attributedTo->can('create', JourneyReview::class)) {
            throw JourneyBookingException::unauthorized();
        }

        $journey = Journey::query()->findOrFail((int) $attributes['journey_id']);
        $booking = $this->bookingFor($journey, $attributes['journey_booking_id'] ?? null);

        $rating = (int) $attributes['rating'];

        if ($rating < 1 || $rating > 5) {
            throw JourneyBookingException::invalidRating();
        }

        $status = JourneyReviewStatus::tryFrom((string) ($attributes['status'] ?? '')) ?? JourneyReviewStatus::Pending;

        return DB::transaction(function () use ($attributedTo, $attributes, $journey, $booking, $rating, $status): JourneyReview {
            $review = new JourneyReview([
                'journey_id' => $journey->getKey(),
                'journey_booking_id' => $booking?->getKey(),
                'created_by_admin_id' => $attributedTo->getKey(),
                'rating' => $rating,
                'comment' => $this->trimmed($attributes['comment'] ?? null),
                // The date a reader sees. An administrator may back-date a
                // review to when the journey was actually travelled; left
                // empty it is simply now.
                'submitted_at' => $this->reviewedAt($attributes['reviewed_at'] ?? null),
                'submitted_locale' => app()->getLocale(),
                'display_name' => $this->trimmed($attributes['display_name']) ?? '',
            ]);

            $review->forceFill([
                'status' => $status,
                'published_at' => $status === JourneyReviewStatus::Published ? now() : null,
                'moderated_at' => now(),
                'moderated_by_admin_id' => $attributedTo->getKey(),
            ])->save();

            activity('journeys')
                ->performedOn($review)
                ->causedBy($attributedTo)
                ->withProperties([
                    'journey_id' => $journey->getKey(),
                    'journey_booking_id' => $booking?->getKey(),
                    'rating' => $rating,
                    'status' => $status->value,
                    // Recorded so the trail never reads as though an
                    // administrator's write-up were a verified journey.
                    'authored_by' => 'admin',
                    'is_verified' => $review->isVerified(),
                ])
                ->log('journey_review.created_by_admin');

            return $review->refresh();
        });
    }

    /**
     * A booking may be named, and then it must be a booking of this very
     * journey — attaching somebody else's booking would make the review
     * claim a verification it has no basis for.
     */
    private function bookingFor(Journey $journey, int|string|null $bookingId): ?JourneyBooking
    {
        if (blank($bookingId)) {
            return null;
        }

        $booking = JourneyBooking::query()->find((int) $bookingId);

        if ($booking === null || (int) $booking->journey_id !== (int) $journey->getKey()) {
            throw JourneyBookingException::bookingNotOnJourney();
        }

        return $booking;
    }

    private function reviewedAt(?string $value): Carbon
    {
        return blank($value) ? now() : Carbon::parse($value);
    }

    private function trimmed(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
