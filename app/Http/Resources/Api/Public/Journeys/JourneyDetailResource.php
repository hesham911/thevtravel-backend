<?php

namespace App\Http\Resources\Api\Public\Journeys;

use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use App\Models\JourneyGalleryImage;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyExtras;
use App\Services\Journeys\JourneyReviewSummary;
use App\Support\Journeys\JourneyIcon;
use App\Support\Media\ContentIcon;
use App\Support\Media\JourneyImagePayload;
use App\Support\Media\PublicMediaUrl;
use App\Support\Seo\LocalizedSeo;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A journey as its own page: the card payload plus every section the
 * tabbed detail layout renders.
 *
 * `has_detail_content` says whether any of those sections has been written
 * yet. The frontend's fixtures called the opposite of it `catalogOnly`: a
 * record that is in the catalogue but whose itinerary, inclusions and
 * practical information are still to come. It is a statement about how
 * complete the content is — NOT a publication state. A journey is draft or
 * published and nothing else, and a draft is not served here at all.
 *
 * `reviews` carries the rating summary — average, count and the
 * distribution behind the bars — built from published reviews only. The
 * reviews themselves and the Traveler Moments collage are their own
 * endpoints, so a journey with hundreds of them does not put them all in
 * this payload.
 *
 * @mixin Journey
 */
class JourneyDetailResource extends JourneyCardResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return array_merge(parent::toArray($request), [
            'country_code' => $this->country_code,
            'group' => $this->translated('group_label', $locale),
            'guide_languages' => $this->resource->resolvedGuideLanguages($locale),
            'has_detail_content' => $this->resource->hasDetailContent(),
            'overview' => [
                'body' => $this->translated('overview', $locale),
                'features' => self::cards($this->resource->features, $locale),
            ],
            'itinerary' => [
                'heading' => $this->translated('itinerary_heading', $locale),
                'intro' => $this->translated('itinerary_intro', $locale),
                'stops' => self::stops($this->resource->itineraryStops, $locale),
                'media' => $this->itineraryMedia($locale),
            ],
            'excluded' => self::cards($this->resource->excludedItems, $locale),
            'included' => [
                'heading' => $this->translated('included_heading', $locale),
                'intro' => $this->translated('included_intro', $locale),
                'items' => self::cards($this->resource->includedItems, $locale),
            ],
            'gallery' => [
                'intro' => $this->translated('gallery_intro', $locale),
                'photos' => self::photos($this->resource->galleryImages, $locale),
            ],
            'good_to_know' => [
                'heading' => $this->translated('good_to_know_heading', $locale),
                'intro' => $this->translated('good_to_know_intro', $locale),
                'items' => self::cards($this->resource->goodToKnowItems, $locale),
            ],
            'is_preview' => (bool) $this->resource->getAttribute('is_preview'),
            'booking_options' => app(JourneyExtras::class)->publicOptions($this->resource),
            'option_required' => (bool) $this->option_required,
            'pricing' => [
                'currency' => $this->currency,
                // The lowest adult price the journey can be booked at, from
                // its operating costs. The key name is unchanged so existing
                // consumers keep working; what it holds is now a price
                // somebody can actually book, which the old
                // `base_adult_price` column no longer is.
                'base_adult_price' => $this->resource->indicativeAdultPrice(),
                'adult_price_from' => $this->resource->indicativeAdultPrice(),
                // Null price means the journey is not configured for any
                // party size yet, and the booking form must offer no price
                // at all rather than one the quote endpoint would refuse.
                'bookable' => ! $this->resource->getAttribute('is_preview') && $this->resource->isBookableUnderCostModel(),
                // The whole age-band policy, priced for this journey, so a
                // consumer never has to restate the bands or the rounding.
                'age_bands' => $this->resource->pricedAgeBands(),
                // What the booking form may offer, read from the operation's
                // own limits rather than written into the frontend: a party
                // of five cannot be sold Private, and a party of two cannot
                // be sold Group.
                'booking_types' => self::bookingTypes(),
                'price_on_request_above' => JourneyCostPricing::AUTO_PRICED_MAX_PARTY,
                'configurations' => array_map(fn ($price): array => $price->toPublicArray(), app(JourneyCostPricing::class)->bookableSizes($this->resource)),
            ],
            // The summary above the reviews tab. The reviews themselves are
            // their own paginated endpoint: a journey with four hundred of
            // them should not put all four hundred in the page payload.
            'reviews' => JourneyReviewSummary::for($this->resource),
            'related' => JourneyCardResource::collection($this->publishedRelated()),
            'seo' => [
                'meta_title' => $this->translated('meta_title', $locale),
                'meta_description' => $this->translated('meta_description', $locale),
                'canonical_url' => $this->resource->resolvedPublicUrl($locale),
                'alternates' => collect($this->resource->alternateUrls())->map(fn (string $url, string $hreflang): array => ['hreflang' => $hreflang, 'url' => $url])->values()->all(),
                'is_indexable' => ! $this->resource->getAttribute('is_preview') && LocalizedSeo::indexable($this->resource, $locale),
            ],
        ]);
    }

    /**
     * Only published related journeys are served, so a draft can never be
     * surfaced through another journey's recommendations.
     *
     * @return Collection<int, Journey>
     */
    private function publishedRelated(): Collection
    {
        return $this->resource->relatedJourneys
            ->filter(fn (Journey $journey): bool => $journey->status === ContentStatus::Published)
            ->values();
    }

    /**
     * The video card beside the itinerary. Returned whenever a poster or a
     * URL exists; the frontend decides whether it can actually play it —
     * without a usable source it renders the poster alone, exactly as it
     * does today.
     *
     * @return array<string, mixed>|null
     */
    private function itineraryMedia(string $locale): ?array
    {
        $poster = PublicMediaUrl::make($this->getFirstMedia('itinerary_poster')?->getFullUrl());
        $title = $this->translated('itinerary_media_title', $locale);

        if (blank($poster) && blank($this->itinerary_video_url)) {
            return null;
        }

        return [
            'type' => 'video',
            'src' => $this->itinerary_video_url,
            'poster' => $poster === null ? null : ['url' => $poster, 'alt' => $title],
            'title' => $title,
        ];
    }

    /**
     * One card list — feature, included entry or good-to-know entry.
     *
     * `icon` is the legacy slug, kept so a consumer written against the old
     * payload does not break. The card's mark is the uploaded artwork
     * beside it (see ContentIcon); a card with no upload draws no mark
     * rather than one borrowed from the icons the site ships.
     *
     * @param  Collection<int, JourneyContentItem>  $items
     * @return list<array<string, mixed>>
     */
    /**
     * The booking types and their party limits, so the frontend validates
     * the same request bounds the backend enforces.
     *
     * Shared transportation is named explicitly: a Group customer is
     * agreeing to travel with other bookings, and that has to be on the page
     * rather than in the terms.
     *
     * @return list<array{value: string, min_travelers: int, max_travelers: int, shares_vehicle: bool}>
     */
    private static function bookingTypes(): array
    {
        return array_map(
            fn (JourneyBookingType $type): array => [
                'value' => $type->value,
                'min_travelers' => $type->minTravelers(),
                'max_travelers' => $type->maxRequestTravelers(),
                'shares_vehicle' => $type === JourneyBookingType::Group,
            ],
            JourneyBookingType::cases(),
        );
    }

    private static function cards(Collection $items, string $locale): array
    {
        return $items->map(fn (JourneyContentItem $item): array => [
            'id' => $item->id,
            'icon' => JourneyIcon::isContentIcon($item->icon) ? $item->icon : match ($item->group->value) {
                'included' => 'check',
                'excluded' => 'minus',
                'feature' => 'compass',
                'itinerary_stop' => 'pin',
                default => 'help-circle',
            },
            ...ContentIcon::payload($item),
            'title' => self::translationOf($item, 'title', $locale),
            'description' => self::translationOf($item, 'description', $locale),
        ])->values()->all();
    }

    /**
     * The itinerary's stops. Icons follow the same rule as cards().
     *
     * @param  Collection<int, JourneyContentItem>  $items
     * @return list<array<string, mixed>>
     */
    private static function stops(Collection $items, string $locale): array
    {
        return $items->map(fn (JourneyContentItem $item): array => [
            'id' => $item->id,
            'time' => $item->time_label,
            'icon' => JourneyIcon::isContentIcon($item->icon) ? $item->icon : match ($item->group->value) {
                'included' => 'check',
                'excluded' => 'minus',
                'feature' => 'compass',
                'itinerary_stop' => 'pin',
                default => 'help-circle',
            },
            ...ContentIcon::payload($item),
            'title' => self::translationOf($item, 'title', $locale),
            'description' => self::translationOf($item, 'description', $locale),
        ])->values()->all();
    }

    /**
     * @param  Collection<int, JourneyGalleryImage>  $images
     * @return list<array{url: string, alt: ?string}>
     */
    private static function photos(Collection $images, string $locale): array
    {
        return $images
            ->map(fn (JourneyGalleryImage $image): ?array => ($url = PublicMediaUrl::make($image->getFirstMedia('image')?->getFullUrl())) === null
                ? null
                : [
                    'id' => $image->id,
                    'url' => $url,
                    'alt' => self::translationOf($image, 'alt', $locale),
                    ...JourneyImagePayload::make($image->getFirstMedia('image'), $locale),
                ])
            // A gallery row whose photo was removed is simply not a photo;
            // serving it would put an empty frame in the grid.
            ->filter()
            ->values()
            ->all();
    }
}
