<?php

namespace App\Http\Resources\Api\Public\Journeys;

use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyReviewRules;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Translatable\HasTranslations;

/**
 * What the customer review page is allowed to know about a booking.
 *
 * Reached with the booking's review token, which anybody holding the link
 * holds — a QR code on a card can be photographed, and a WhatsApp message
 * can be forwarded. So this payload is written from the other direction:
 * not "what does the page need" but "what would be safe in a stranger's
 * hands".
 *
 * Present: the journey's title, cover photo and date, so the customer knows
 * which day they are writing about, the booking's own photographs, and the
 * review they have already left if they have left one.
 *
 * Absent, deliberately: the price, anything about payment, the driver, the
 * guide, the customer's own phone number or email, the booking reference,
 * and every internal note. None of it is needed to write a review, and all
 * of it would be a leak.
 *
 * @mixin JourneyBooking
 */
class JourneyReviewContextResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();
        $journey = $this->resource->journey;
        $review = $this->resource->review;

        return [
            'journey' => [
                'title' => self::translated($journey, 'title', $locale),
                'summary' => self::translated($journey, 'short_description', $locale),
                'location' => self::translated($journey, 'location_label', $locale),
                'image' => [
                    'url' => PublicMediaUrl::make($journey?->getFirstMedia('cover')?->getFullUrl()),
                    'alt' => self::translated($journey, 'image_alt', $locale),
                ],
            ],
            'travel_date' => $this->travel_date->toDateString(),
            'photos' => $this->bookingPhotos(),
            // The rules the form enforces as the customer types, so the
            // character counter and the API can never disagree.
            'rules' => JourneyReviewRules::toArray(),
            'review' => $review === null ? null : [
                'rating' => $review->rating,
                'comment' => $review->comment,
                'submitted_at' => $review->submitted_at?->toDateString(),
                // Which photos they chose, so a returning customer sees
                // their own selection rather than a blank gallery.
                'photo_media_ids' => $review->photos->pluck('media_id')->map(fn ($id): int => (int) $id)->values()->all(),
                // Never the moderation state: whether the team has
                // published it is not the customer's business and saying
                // "rejected" to someone who wrote in good faith helps
                // nobody.
            ],
        ];
    }

    /**
     * The booking's own photographs, addressed through the token that
     * opened this page. The url carries the token, so a photo id on its own
     * reveals nothing.
     *
     * @return list<array{id: int, url: string, alt: string|null}>
     */
    private function bookingPhotos(): array
    {
        return $this->resource->photos()
            ->map(fn (Media $media): array => [
                'id' => $media->getKey(),
                'url' => route('public.journey-reviews.photo', [
                    'token' => $this->resource->review_token,
                    'media' => $media->getKey(),
                ]),
                'alt' => $media->getCustomProperty('alt'),
            ])
            ->values()
            ->all();
    }

    /** @param  (HasTranslations&Model)|null  $record */
    private static function translated(?object $record, string $attribute, string $locale): ?string
    {
        if ($record === null) {
            return null;
        }

        $value = $record->getTranslation($attribute, $locale);

        return filled($value) ? $value : null;
    }
}
