<?php

namespace App\Http\Resources\Api\Public;

use App\Support\Media\ContentIcon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FaqCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'slug' => $this->slug,
            'name' => $this->getTranslation('name', $locale),
            'description' => $this->getTranslation('description', $locale),
            // The legacy icon slug. Kept so a consumer written against the
            // old payload does not break; the chip's mark is the uploaded
            // file below, and a category with no upload has no mark rather
            // than one borrowed from the icons the site ships.
            'icon' => $this->icon,
            ...ContentIcon::payload($this->resource),
            'sort_order' => $this->sort_order,
        ];
    }
}
