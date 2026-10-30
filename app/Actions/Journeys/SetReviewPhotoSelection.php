<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyReview;
use App\Models\JourneyReviewPhoto;
use Illuminate\Support\Facades\DB;

/**
 * Attaches a booking's photos to its review, and decides which of them the
 * public may see.
 *
 * This is how the ordinary case works: the customer writes their review on
 * the day, the photographs are uploaded a week later, and a moderator then
 * puts the right ones with the right review. It is also how a moderator
 * narrows down a selection the customer made.
 *
 * Three facts, kept apart:
 *
 *   the customer's selection  never overwritten. A row the customer chose
 *                             keeps `selected_by_customer` even when a
 *                             moderator unpublishes it, because what they
 *                             chose is part of the record.
 *   the moderator's selection what the moderator added afterwards.
 *   publication               approved one photograph at a time, and only
 *                             with the customer's consent on file.
 *
 * Publishing without that consent is refused outright FOR A BOOKING'S
 * photographs. These are pictures of identifiable people on their holiday:
 * having them in the company's hands is not permission to put them on a
 * public page. A review an administrator wrote with their own uploaded
 * photographs has no customer to ask, so no consent is required of it —
 * the gate is about whose photograph it is, not about who is publishing.
 */
class SetReviewPhotoSelection
{
    /**
     * @param  list<int>  $attachedMediaIds  every photo that should be on the review
     * @param  list<int>  $publishedMediaIds  the subset approved for public display
     */
    public function handle(JourneyReview $review, Admin $admin, array $attachedMediaIds, array $publishedMediaIds = []): JourneyReview
    {
        if (! $admin->can('moderate', $review)) {
            throw JourneyBookingException::unauthorized();
        }

        // Both sources at once: a booking's photographs when there is a
        // booking, and anything an administrator uploaded onto the review
        // itself. A review written in the dashboard has only the second.
        $available = $review->availableMedia()
            ->map(fn ($media): int => (int) $media->getKey())
            ->all();

        $attached = array_values(array_unique(array_map('intval', $attachedMediaIds)));
        $published = array_values(array_unique(array_map('intval', $publishedMediaIds)));

        // A photo that is not this booking's is refused rather than ignored:
        // a moderator picking from the wrong booking should be told.
        if (array_diff($attached, $available) !== [] || array_diff($published, $available) !== []) {
            throw JourneyBookingException::photoNotOnBooking();
        }

        // Only a customer's own booking photographs need their permission.
        if ($published !== []
            && $review->journey_booking_id !== null
            && ! $review->hasPhotoPublicationConsent()) {
            throw JourneyBookingException::publicationNeedsConsent();
        }

        // Anything approved for publication is on the review by definition.
        $attached = array_values(array_unique([...$attached, ...$published]));

        DB::transaction(function () use ($review, $admin, $attached, $published): void {
            $existing = $review->photos()->get()->keyBy('media_id');

            foreach ($attached as $position => $mediaId) {
                $row = $existing->get($mediaId);
                $isPublished = in_array($mediaId, $published, strict: true);

                if ($row === null) {
                    JourneyReviewPhoto::query()->create([
                        'journey_review_id' => $review->getKey(),
                        'media_id' => $mediaId,
                        'selected_by_customer' => false,
                        'selected_by_admin' => true,
                        'is_published' => $isPublished,
                        'sort_order' => $position,
                        'published_by_admin_id' => $isPublished ? $admin->getKey() : null,
                        'published_at' => $isPublished ? now() : null,
                    ]);

                    continue;
                }

                $row->forceFill([
                    'selected_by_admin' => true,
                    'is_published' => $isPublished,
                    'sort_order' => $position,
                    'published_by_admin_id' => $isPublished ? ($row->published_by_admin_id ?? $admin->getKey()) : $row->published_by_admin_id,
                    'published_at' => $isPublished ? ($row->published_at ?? now()) : $row->published_at,
                ])->save();
            }

            // A photo the moderator dropped from the review stops being
            // published, but the customer's own selection is kept on record
            // rather than deleted.
            foreach ($existing as $mediaId => $row) {
                if (in_array((int) $mediaId, $attached, strict: true)) {
                    continue;
                }

                if ($row->selected_by_customer) {
                    $row->forceFill(['is_published' => false, 'selected_by_admin' => false])->save();

                    continue;
                }

                $row->delete();
            }
        });

        activity('journeys')
            ->performedOn($review)
            ->causedBy($admin)
            ->withProperties([
                'journey_booking_id' => $review->journey_booking_id,
                'attached_media_ids' => $attached,
                'published_media_ids' => $published,
                'has_publication_consent' => $review->hasPhotoPublicationConsent(),
            ])
            ->log('journey_review.photos_updated');

        return $review->refresh()->load('photos');
    }
}
