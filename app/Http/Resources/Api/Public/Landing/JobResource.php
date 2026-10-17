<?php

namespace App\Http\Resources\Api\Public\Landing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class JobResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();
        $description = $this->getTranslation('description', $locale);

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->getTranslation('title', $locale),
            'location' => $this->getTranslation('location', $locale),
            'work_type' => $this->work_type?->value,
            'employment_type' => $this->employment_type?->value,
            'short_description' => $description !== null ? Str::limit($description, 150) : null,
            'applicants_count' => (int) ($this->applications_count ?? $this->applications()->count()),
            'posted_at' => $this->posted_at?->toIso8601String(),
        ];
    }
}
