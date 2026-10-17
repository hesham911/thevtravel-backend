<?php

namespace App\Http\Resources\Api\Public;

use App\Http\Resources\Api\Public\Landing\ServiceCategoryImagesResource;
use App\Models\ServiceCategory;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServicesPageCategoryResource extends JsonResource
{
    public function __construct(mixed $resource, private readonly ?string $selectedCategoryKey)
    {
        parent::__construct($resource);
    }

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
            'list-services' => $this->whenLoaded('services', fn () => $this->services
                ->map(fn ($service): array => [
                    'id' => $service->id,
                    'title' => $service->getTranslation('title', $locale),
                ])
                ->values()
                ->all()),
            'selected' => $this->key === $this->selectedCategoryKey,
        ];
    }
}
