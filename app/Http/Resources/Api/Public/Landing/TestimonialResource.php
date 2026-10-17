<?php

namespace App\Http\Resources\Api\Public\Landing;

use App\Support\Media\PublicMediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TestimonialResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'id' => $this->id,
            'author_name' => $this->author_name,
            'author_role' => $this->getTranslation('author_role', $locale),
            'review' => $this->getTranslation('review', $locale),
            'rating' => $this->rating,
            'avatar_url' => PublicMediaUrl::make($this->getFirstMedia('avatar')?->getFullUrl()),
        ];
    }
}
