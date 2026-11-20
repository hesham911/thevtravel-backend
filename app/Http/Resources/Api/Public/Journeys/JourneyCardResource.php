<?php

namespace App\Http\Resources\Api\Public\Journeys;

use App\Models\Journey;
use App\Services\Journeys\JourneyReviewSummary;
use App\Support\Media\ContentIcon;
use App\Support\Media\JourneyImagePayload;
use App\Support\Media\PublicMediaUrl;
use App\Support\Pricing\AgeBandPricing;
use App\Support\Seo\LocalizedSeo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A journey as a catalogue card: what /journeys, the home page's featured
 * row and "You might also like" all render.
 *
 * Every translatable value is already resolved to the request locale, so a
 * frontend receives plain strings and never a per-language object — the
 * same contract the Website Content endpoints follow.
 *
 * `reviews` summarises the journey's PUBLISHED reviews only. A journey
 * nobody has reviewed yet gets a null average and a zero count, so the card
 * shows its "No reviews yet" state rather than a figure nothing produced.
 *
 * @mixin Journey
 */
class JourneyCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();
        $reviews = JourneyReviewSummary::for($this->resource);

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->translated('title', $locale),
            'short_description' => $this->translated('short_description', $locale),
            'duration' => $this->translated('duration_label', $locale),
            'location' => $this->translated('location_label', $locale),
            'badge' => $this->translated('badge', $locale),
            'tags' => $this->resource->resolvedTags($locale),
            'destination' => $this->when(
                $this->resource->relationLoaded('destination') || $this->destination_id !== null,
                fn (): ?array => $this->destination === null ? null : [
                    'slug' => $this->destination->slug,
                    'name' => self::translationOf($this->destination, 'name', $locale),
                ],
            ),
            'interest' => $this->when(
                $this->resource->relationLoaded('interest') || $this->interest_id !== null,
                fn (): ?array => $this->interest === null ? null : [
                    'slug' => $this->interest->slug,
                    'name' => self::translationOf($this->interest, 'name', $locale),
                    // The legacy slug, plus the uploaded artwork that is the
                    // chip's actual mark — see ContentIcon.
                    'icon' => $this->interest->icon,
                    ...ContentIcon::payload($this->interest),
                ],
            ),
            'image' => [
                'url' => PublicMediaUrl::make($this->getFirstMedia('cover')?->getFullUrl()),
                'alt' => $this->translated('image_alt', $locale),
                'position' => $this->image_position,
                ...JourneyImagePayload::make($this->getFirstMedia('cover'), $locale),
            ],
            'price' => [
                // A price the catalogue holds in another currency is served
                // as no price at all, so the site shows "Price on request"
                // rather than printing that number with a dollar sign in
                // front of it. Nothing is converted and the stored figure is
                // left exactly as it is; booking the journey is refused for
                // the same reason (see JourneyBookingPricing).
                'amount' => $this->resource->isPricedInLedgerCurrency()
                    ? AgeBandPricing::format($this->base_adult_price)
                    : null,
                'currency' => $this->currency,
            ],
            // Built from published reviews only, so the figure above a
            // list always matches the list. A journey with none gets a
            // null average rather than 0.0, which would read as "rated
            // nought out of five".
            'reviews' => [
                'average_rating' => $reviews['average_rating'],
                'count' => $reviews['count'],
            ],
            'details_path' => LocalizedSeo::localizedPath($this->resource, $locale),
        ];
    }

    /** The attribute in the request locale, falling back as HasTranslations does, or null when blank. */
    protected function translated(string $attribute, string $locale): ?string
    {
        return self::translationOf($this->resource, $attribute, $locale);
    }

    public static function translationOf(object $record, string $attribute, string $locale): ?string
    {
        $value = $record->getTranslation($attribute, $locale);

        return filled($value) ? $value : null;
    }
}
