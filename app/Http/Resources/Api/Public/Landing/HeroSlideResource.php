<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Home hero slider is driven by the real Service Categories (see the
 * "landing" API plan) instead of an independently admin-managed list, so a
 * slide always matches what's actually on the Services page — one title,
 * one hero image, one route, no separate content to keep in sync. Used both by
 * `/api/home` (`hero_slider`) and by the public page endpoints, where it
 * fills the Home hero section's `items` (see Api\Public\PageSectionResource).
 */
class HeroSlideResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            'title' => $this->getTranslation('name', $locale),
            // Kept for existing consumers: the hero slide image (legacy `image`
            // fallback included). New code should read `images.hero_image`.
            'image_url' => PublicMediaUrl::make($this->heroImage()?->getFullUrl()),
            'images' => new ServiceCategoryImagesResource($this->resource),
            'route' => "/services/{$this->key}",
        ];
    }
}
