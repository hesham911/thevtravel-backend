<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Models\ServiceCategory;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServiceCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->getTranslation('name', $locale),
            // Kept unchanged for existing consumers: the legacy single `image`
            // upload this card rendered before the slot split. The card's
            // real visual is now the vector — read `images.vector` instead.
            'image_url' => PublicMediaUrl::make($this->getFirstMedia(ServiceCategory::MEDIA_LEGACY_IMAGE)?->getFullUrl()),
            'images' => new ServiceCategoryImagesResource($this->resource),
            'services' => ServiceResource::collection($this->whenLoaded('services')),
        ];
    }
}
