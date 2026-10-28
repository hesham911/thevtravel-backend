<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Services\Localization\ArrayLocalizer;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PageSectionItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        // The row's structured extras (ContentItemFields) — bilingual leaves
        // in `data`, resolved to the request locale the same way a section's
        // own `data` is. Sections that don't declare them simply get nulls /
        // an empty list, so the item shape is identical across sections.
        $data = app(ArrayLocalizer::class)->localize($this->data ?? [], $locale);

        return [
            'id' => $this->id,
            'title' => $this->title !== null ? $this->getTranslation('title', $locale) : null,
            'subtitle' => $data['subtitle'] ?? null,
            // A stat card's figure ("150+") — sections declaring
            // ContentItemFields::VALUE; `title` is then the card's label.
            'value' => $data['value'] ?? null,
            'description' => $this->description !== null ? $this->getTranslation('description', $locale) : null,
            'points_label' => $data['points_label'] ?? null,
            'points' => array_values(array_filter(
                is_array($data['points'] ?? null) ? $data['points'] : [],
                fn (mixed $point): bool => is_string($point) && $point !== '',
            )),
            'icon' => $this->icon,
            'link' => $this->link,
            // Five separate collections: `icon_image` is the small uploaded
            // icon (sections declaring ContentItemFields::ICON_IMAGE, or the
            // optional per-row override of the `icon` slug for sections
            // declaring ContentItemFields::ICON_UPLOAD), `icon_image_dark`
            // its dark-theme variant, with
            // `icon_image_active` its active/selected state (sections also
            // declaring ContentItemFields::ICON_IMAGE_ACTIVE), `image` the
            // row's main artwork/illustration — for slider rows the small
            // foreground visual — and `background_image` the large slide
            // background (ContentItemFields::BACKGROUND_IMAGE). Independent
            // assets: a missing background is null, never the foreground, and
            // a row with no active icon is null, never the inactive one.
            'icon_image_url' => PublicMediaUrl::make($this->getFirstMedia('icon_image')?->getFullUrl()),
            // The dark-theme counterpart of the uploaded icon, for sections
            // declaring ContentItemFields::ICON_UPLOAD_DARK. Null means the
            // frontend uses the light file in both themes — an icon that
            // reads in either needs only one file — and a row with no
            // upload at all falls back to its `icon` slug above.
            'icon_image_dark_url' => PublicMediaUrl::make($this->getFirstMedia('icon_image_dark')?->getFullUrl()),
            'icon_image_active_url' => PublicMediaUrl::make($this->getFirstMedia('icon_image_active')?->getFullUrl()),
            'image_url' => PublicMediaUrl::make($this->getFirstMedia('image')?->getFullUrl()),
            'background_image_url' => PublicMediaUrl::make($this->getFirstMedia('background_image')?->getFullUrl()),
        ];
    }
}
