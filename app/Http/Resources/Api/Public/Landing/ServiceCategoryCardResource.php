<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Models\ServiceCategory;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One service-category card — Home "Our Services" and the Services page's
 * own category cards share this exact shape: a real Service Category with
 * its published subservice names nested inside. Like HeroSlideResource, it
 * is a view over the ServiceCategory/Service business records — there is
 * no separate CMS copy of the cards to keep in sync — but it carries the
 * nested service list the design's cards need, which the hero slide does
 * not. Only the fields the card renders are exposed (a service's
 * description/features/image belong to the paginated Services list, not
 * here); the card's "01 / 02 / 03" number is presentation-only and comes
 * from the card's position in the `items` array.
 *
 * `key` is the category's stable, locale-independent identifier — the
 * value the Services page sends back as `?category_key=` to GET
 * /api/public/pages/services when a card is clicked (never the translated
 * title). `route` is the same key as a frontend path, for Home.
 *
 * Fills the Home `our_services` and Services `categories` sections'
 * `items` on the public page endpoints (see Api\Public\PageSectionResource).
 */
class ServiceCategoryCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            'key' => $this->key,
            'title' => $this->getTranslation('name', $locale),
            // Kept unchanged for existing consumers: the legacy single `image`
            // upload this card rendered before the slot split. The card's
            // real visual is now the vector — read `images.vector` instead.
            'image_url' => PublicMediaUrl::make($this->getFirstMedia(ServiceCategory::MEDIA_LEGACY_IMAGE)?->getFullUrl()),
            'images' => new ServiceCategoryImagesResource($this->resource),
            'route' => "/services/{$this->key}",
            'services' => $this->whenLoaded('services', fn () => $this->services
                ->map(fn ($service): array => [
                    'id' => $service->id,
                    'title' => $service->getTranslation('title', $locale),
                ])
                ->values()
                ->all()),
        ];
    }
}
