<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Models\Service;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A Service's images keyed by WHERE each one appears on the site:
 *
 *  - vector: the vector / icon / illustration representing the service in
 *    cards and visual blocks. No fallback.
 *  - main: the main photo — the service's detail block on the Services
 *    page and any section that needs a real image. Falls back to the
 *    legacy single `image` upload, which was this block photo, until a
 *    dedicated one is uploaded.
 *
 * Every slot is nullable. Embedded as `images` by Landing\ServiceResource.
 *
 * @property-read Service $resource
 */
class ServiceImagesResource extends JsonResource
{
    /** @return array{vector: ?string, main: ?string} */
    public function toArray(Request $request): array
    {
        return [
            'vector' => PublicMediaUrl::make($this->resource->vectorImage()?->getFullUrl()),
            'main' => PublicMediaUrl::make($this->resource->mainImage()?->getFullUrl()),
        ];
    }
}
