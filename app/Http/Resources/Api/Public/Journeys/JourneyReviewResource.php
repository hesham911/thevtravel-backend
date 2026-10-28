<?php

namespace App\Http\Resources\Api\Public\Journeys;

use App\Models\JourneyReview;
use App\Models\JourneyReviewPhoto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A published review, as the public may see it.
 *
 * What is NOT here is the point of the class: no customer name beyond the
 * display form the site has always used, no phone number, no email, no
 * booking reference, no review token, no price and nothing financial. The
 * review page and the journey page get what a reader needs and nothing a
 * reader could be harmed by.
 *
 * `is_verified` says the journey behind this review was actually performed.
 * It is read from the booking and is independent of publication: a
 * moderator approving a review does not make it verified, and the frontend
 * is given the two facts separately so it cannot confuse them either.
 *
 * Photos are only the ones approved for public display, one at a time, by
 * a moderator, and only while the customer's publication consent stands.
 *
 * @mixin JourneyReview
 */
class JourneyReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $travelledOn = $this->resource->travelledOn();

        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'display_name' => $this->display_name,
            // When the journey was travelled, not when the review was
            // typed: "Traveled in October 2026" is what a reader is asking.
            'travelled_on' => $travelledOn?->toDateString(),
            'published_at' => $this->published_at?->toDateString(),
            'is_verified' => $this->resource->isVerified(),
            'photos' => $this->publicPhotos(),
        ];
    }

    /** @return list<array{id: int, url: string, alt: string|null}> */
    private function publicPhotos(): array
    {
        return $this->resource->publishablePhotos()
            ->map(function (JourneyReviewPhoto $photo): ?array {
                $media = $photo->media;

                if ($media === null) {
                    return null;
                }

                return [
                    'id' => $media->getKey(),
                    // Served through the application rather than from a
                    // public folder: these are photographs of customers,
                    // and the route checks that this particular one is
                    // approved before it streams a byte.
                    'url' => route('public.journey-review-photos.show', ['media' => $media->getKey()]),
                    'alt' => $media->getCustomProperty('alt'),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
