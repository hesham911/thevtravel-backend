<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Models\ServiceCategory;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A Service Category's images keyed by WHERE each one appears on the site,
 * so the frontend never has to guess which upload belongs to which slot:
 *
 *  - hero_image: the category's slide in the Home HERO slider. Falls back
 *    to the legacy single `image` upload, which the hero slider already
 *    rendered, until a dedicated hero image is uploaded.
 *  - vector: the vector / illustration that IS the category card visual
 *    (Home "Our Services" and the Services page cards). No fallback — the
 *    legacy image was a photo, not an illustration.
 *
 * The Home technology-banner slider's background/foreground are not
 * category images: they belong to that section's own slide rows and are
 * served by PageSectionItemResource (image_url / background_image_url).
 *
 * Every slot is nullable — a record uploaded before the split, or one
 * whose admin has not filled every slot yet, must still serialize.
 * Embedded as `images` by every resource that serializes a category.
 *
 * @property-read ServiceCategory $resource
 */
class ServiceCategoryImagesResource extends JsonResource
{
    /** @return array{hero_image: ?string, vector: ?string} */
    public function toArray(Request $request): array
    {
        return [
            'hero_image' => PublicMediaUrl::make($this->resource->heroImage()?->getFullUrl()),
            'vector' => PublicMediaUrl::make($this->resource->vectorImage()?->getFullUrl()),
        ];
    }
}
