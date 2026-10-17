<?php

namespace App\Http\Resources\Api\Public\Landing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full public shape of one JobPosting for GET /api/jobs/{slug}.
 *
 * `content` is an additive alias of `description` — the posting's primary
 * body — so the detail page carries the same title/content/meta_title/
 * meta_description contract as the CMS-driven pages without a Page row per
 * job. `meta_title`/`meta_description` are the optional per-posting
 * overrides resolved through the model's fallbacks (job title, trimmed
 * description). Every pre-existing key is kept as-is.
 */
class JobDetailResource extends JsonResource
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
            'company_about' => $this->getTranslation('company_about', $locale),
            'description' => $description,
            'content' => $description,
            'min_qualifications' => $this->getTranslation('min_qualifications', $locale) ?? [],
            'preferred_qualifications' => $this->getTranslation('preferred_qualifications', $locale) ?? [],
            'meta_title' => $this->resource->resolvedMetaTitle($locale),
            'meta_description' => $this->resource->resolvedMetaDescription($locale),
            'applicants_count' => (int) ($this->applications_count ?? $this->applications()->count()),
            'posted_at' => $this->posted_at?->toIso8601String(),
        ];
    }
}
