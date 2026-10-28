<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyReviewStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyReview;
use Illuminate\Support\Facades\DB;

/**
 * Decides whether a review is shown publicly.
 *
 * The one place a review's status changes. What it may touch is the
 * moderation columns and nothing else: the rating, the comment and the
 * submission time are the customer's own words and are not editable by
 * anybody, here or anywhere else in the application.
 *
 * Publishing says "we are willing to show this". It says nothing about
 * whether the journey happened — that is read from the booking, and a
 * review of a journey that never ran is published without ever being
 * called verified.
 *
 * Hiding and rejecting both keep everything: a review taken down is still
 * in the table with its text intact, because the company may need to
 * explain later what was said and what it did about it.
 */
class ModerateJourneyReview
{
    public function handle(JourneyReview $review, Admin $admin, JourneyReviewStatus $status, ?string $notes = null): JourneyReview
    {
        if (! $admin->can('moderate', $review)) {
            throw JourneyBookingException::unauthorized();
        }

        $previous = $review->status;

        DB::transaction(function () use ($review, $admin, $status, $notes): void {
            $review->forceFill([
                'status' => $status,
                'moderated_at' => now(),
                'moderated_by_admin_id' => $admin->getKey(),
                'moderation_notes' => $notes ?? $review->moderation_notes,
                // The first publication is remembered; taking a review down
                // and putting it back does not rewrite when it first went
                // public.
                'published_at' => $status === JourneyReviewStatus::Published
                    ? ($review->published_at ?? now())
                    : $review->published_at,
            ])->save();
        });

        activity('journeys')
            ->performedOn($review)
            ->causedBy($admin)
            ->withProperties([
                'journey_booking_id' => $review->journey_booking_id,
                'from' => $previous->value,
                'to' => $status->value,
                'rating' => $review->rating,
                // Stated in the trail so the two are never conflated: a
                // moderator's approval is not a claim about the journey.
                'is_verified' => $review->isVerified(),
            ])
            ->log('journey_review.moderated');

        return $review->refresh();
    }
}
