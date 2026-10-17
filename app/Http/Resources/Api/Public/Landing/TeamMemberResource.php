<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeamMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            'name' => $this->display_name,
            'role' => $this->getTranslation('role', $locale),
            'social_links' => $this->social_links ?? [],
            'photo_url' => PublicMediaUrl::make($this->getFirstMedia('photo')?->getFullUrl()),
        ];
    }
}
