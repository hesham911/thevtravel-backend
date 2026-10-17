<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            'title' => $this->getTranslation('title', $locale),
            'description' => $this->getTranslation('description', $locale),
            'features' => $this->getTranslation('features', $locale) ?? [],
            // Kept for existing consumers: the main image (legacy `image`
            // fallback included). New code should read `images.main`.
            'image_url' => PublicMediaUrl::make($this->mainImage()?->getFullUrl()),
            'images' => new ServiceImagesResource($this->resource),
            'cta_link' => $this->cta_link,
        ];
    }
}
