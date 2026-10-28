<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyReviewStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\JourneyBooking;
use App\Models\JourneyReview;
use App\Models\JourneyReviewPhoto;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Records what a customer wrote about their journey.
 *
 * Reached only through the booking's review token — there is no account and
 * no login, because asking a holidaymaker to register in order to say thank
 * you is how reviews stop being written.
 *
 * Three things this action is careful about:
 *
 *   One review per booking. Enforced by the unique index rather than only
 *   by the check, because a retried request and a double-tapped button both
 *   arrive as two inserts. A second submission is answered with the review
 *   that already exists, so the customer sees "we have your review" rather
 *   than an error they cannot act on.
 *
 *   The rating and the comment are independent of photos. A customer who
 *   writes a review before any photo has been uploaded is the normal case,
 *   not an edge case, and nothing here requires a selection.
 *
 *   Choosing a photo is not permission to publish it. The chosen photos are
 *   recorded as the customer's selection; publication is a separate
 *   moderator decision, and it is additionally gated on the consent flag
 *   the customer themself sets here.
 *
 * Nothing is published by this action. A new review is Pending, and a
 * moderator decides.
 */
class SubmitJourneyReview
{
    /**
     * @param  array{rating: int, comment?: string|null, photo_media_ids?: list<int>, photo_publication_consent?: bool, locale?: string|null}  $data
     * @return array{review: JourneyReview, created: bool}
     */
    public function handle(JourneyBooking $booking, array $data): array
    {
        if (! $booking->allowsReviewAccess()) {
            throw JourneyBookingException::reviewAccessUnavailable();
        }

        $existing = $booking->review()->first();

        if ($existing !== null) {
            return ['review' => $existing, 'created' => false];
        }

        // Only photos that actually belong to this booking may be chosen; a
        // media id from anywhere else is dropped rather than trusted.
        $available = $booking->photos()->pluck('id')->all();
        $chosen = array_values(array_intersect(
            array_map('intval', $data['photo_media_ids'] ?? []),
            array_map('intval', $available),
        ));

        try {
            $review = DB::transaction(function () use ($booking, $data, $chosen): JourneyReview {
                $review = new JourneyReview;
                // `status` is written explicitly rather than left to the
                // column's default: a model created without it reports a
                // null status until something reloads it, and a caller
                // reading the review it was just handed would see no
                // status at all.
                $review->forceFill([
                    'status' => JourneyReviewStatus::Pending,
                    'journey_booking_id' => $booking->getKey(),
                    'journey_id' => $booking->journey_id,
                    'rating' => (int) $data['rating'],
                    'comment' => filled($data['comment'] ?? null) ? trim((string) $data['comment']) : null,
                    'submitted_at' => now(),
                    'submitted_locale' => $data['locale'] ?? null,
                    'display_name' => JourneyReview::displayNameFor($booking->customer_full_name),
                    // Consent is only meaningful where something was chosen,
                    // and is never assumed from the act of choosing.
                    'photo_publication_consent_at' => ($chosen !== [] && ($data['photo_publication_consent'] ?? false))
                        ? now()
                        : null,
                ])->save();

                foreach ($chosen as $position => $mediaId) {
                    JourneyReviewPhoto::query()->create([
                        'journey_review_id' => $review->getKey(),
                        'media_id' => $mediaId,
                        'selected_by_customer' => true,
                        'selected_by_admin' => false,
                        // Never published on submission, whatever the
                        // customer consented to: a moderator approves each
                        // photograph one at a time.
                        'is_published' => false,
                        'sort_order' => $position,
                    ]);
                }

                return $review;
            });
        } catch (UniqueConstraintViolationException) {
            // The unique index on journey_booking_id is the authority: a
            // concurrent submission got there first, and its review is the
            // one the customer should be shown.
            return ['review' => $booking->review()->firstOrFail(), 'created' => false];
        }

        activity('journeys')
            ->performedOn($review)
            ->withProperties([
                'reference' => $booking->reference,
                'journey_id' => $booking->journey_id,
                'rating' => $review->rating,
                'photos_selected' => count($chosen),
                'photo_publication_consent' => $review->hasPhotoPublicationConsent(),
            ])
            ->log('journey_review.submitted');

        return ['review' => $review->load('photos'), 'created' => true];
    }
}
