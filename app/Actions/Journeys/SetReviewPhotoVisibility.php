<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyReview;
use Illuminate\Support\Facades\DB;

/**
 * Releases a review's photographs to Traveler Moments, or withholds them.
 *
 * The other half of publication, and deliberately a separate decision from
 * ModerateJourneyReview. The two surfaces are not the same thing:
 *
 *   the Reviews tab       the words and the rating — the review's `status`.
 *   Traveler Moments      the photographs — this.
 *
 * Collapsing them, as the schema did until now, means hiding a comment also
 * pulls its photographs off the gallery, and showing a photograph drags the
 * comment back onto the tab. Both are decisions a moderator wants to make
 * one at a time: a lovely photograph attached to a complaint, a generous
 * review from someone who would rather not appear in pictures.
 *
 * Releasing a booking's photographs still requires the customer's consent —
 * see JourneyReview::showsPhotosPublicly. Photographs an administrator
 * uploaded onto their own write-up have no customer to ask.
 */
class SetReviewPhotoVisibility
{
    public function handle(JourneyReview $review, Admin $admin, bool $public): JourneyReview
    {
        if (! $admin->can('moderate', $review)) {
            throw JourneyBookingException::unauthorized();
        }

        if ($public
            && $review->journey_booking_id !== null
            && ! $review->hasPhotoPublicationConsent()) {
            throw JourneyBookingException::publicationNeedsConsent();
        }

        $previous = (bool) $review->photos_public;

        DB::transaction(function () use ($review, $public): void {
            $review->forceFill([
                'photos_public' => $public,
                // When it was first released, kept across a later withhold
                // and re-release the same way `published_at` is.
                'photos_public_at' => $public ? ($review->photos_public_at ?? now()) : $review->photos_public_at,
            ])->save();
        });

        activity('journeys')
            ->performedOn($review)
            ->causedBy($admin)
            ->withProperties([
                'journey_booking_id' => $review->journey_booking_id,
                'from' => $previous,
                'to' => $public,
                // Stated so the trail never reads as a claim about the
                // review's own publication, which this does not touch.
                'review_status' => $review->status->value,
            ])
            ->log('journey_review.photos_visibility_changed');

        return $review->refresh();
    }
}
