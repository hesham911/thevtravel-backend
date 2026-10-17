<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Services\Localization\ArrayLocalizer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Generic wrapper for a scalar Website Content section (title/subtitle/body/
 * cta_text/... — whatever keys the section's `data` blob has), reused across
 * every Landing page. Repeated card lists are attached via the `items`
 * relation (see PageSectionItem) when loaded.
 */
class PageSectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();
        $localized = app(ArrayLocalizer::class)->localize($this->data ?? [], $locale);

        return array_merge($localized, [
            'items' => PageSectionItemResource::collection($this->whenLoaded('items')),
        ]);
    }
}
