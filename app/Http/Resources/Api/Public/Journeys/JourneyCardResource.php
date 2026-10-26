<?php

namespace App\Http\Resources\Api\Public\Journeys;

use App\Models\Journey;
use App\Support\Media\PublicMediaUrl;
use App\Support\Pricing\AgeBandPricing;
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
 * `reviews` is deliberately an empty summary rather than a number: reviews
 * are a module of their own and do not exist yet, so the card shows its
 * "No reviews yet" state instead of a figure nothing produced.
 *
 * @mixin Journey
 */
class JourneyCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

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
                    'icon' => $this->interest->icon,
                ],
            ),
            'image' => [
                'url' => PublicMediaUrl::make($this->getFirstMedia('cover')?->getFullUrl()),
                'alt' => $this->translated('image_alt', $locale),
                'position' => $this->image_position,
            ],
            'price' => [
                'amount' => AgeBandPricing::format($this->base_adult_price),
                'currency' => $this->currency,
            ],
            // No review module yet. An empty summary, never an invented
            // average or a fabricated count.
            'reviews' => [
                'average_rating' => null,
                'count' => 0,
            ],
            'details_path' => '/journeys/'.$this->slug,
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
