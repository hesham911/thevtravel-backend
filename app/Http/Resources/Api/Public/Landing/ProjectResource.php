<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProjectResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            'client_name' => $this->client_name,
            'title' => $this->getTranslation('title', $locale),
            'description' => $this->getTranslation('description', $locale),
            'route' => "/projects/{$this->slug}",
            'external_url' => $this->external_url,
            'is_featured' => $this->is_featured,
            'cover_url' => PublicMediaUrl::make($this->getFirstMedia('cover')?->getFullUrl()),
            'gallery' => $this->getMedia('gallery')->map(fn ($media) => $media->getUrl())->values(),
        ];
    }
}
