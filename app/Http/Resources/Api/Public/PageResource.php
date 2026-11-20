<?php

namespace App\Http\Resources\Api\Public;

use App\Enums\ContentStatus;
use App\Services\Localization\ArrayLocalizer;
use App\Support\Media\PublicMediaUrl;
use App\Support\Seo\LocalizedSeo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;

/**
 * Page-level metadata, kept distinct from section content.
 *
 * `title` is the page's own label (pages.label). Static content pages
 * (privacy-policy and terms-and-conditions) model their heading and SEO as a
 * `content` section instead — see WebsiteContentDefinitions'
 * staticContentSection() — so that section's `data` still takes precedence
 * where it exists, and the label is the fallback for section-driven pages.
 * Contact Us now uses explicit `hero` and `get_in_touch` sections; an older
 * published `content` row remains a read-only page-level compatibility
 * fallback while existing installations converge.
 *
 * `meta_title`/`meta_description` read the pages columns first, falling back
 * to the same `content` section for the static pages that already store them
 * there. `content` is the page-level body and is meaningful only for those
 * static pages; a section-driven page legitimately has none.
 *
 * Since Phase 3I the response exposes `key` only — `slug` is gone, with no
 * fallback. `sections` carries the published, definition-filtered sections
 * eager-loaded by PageController::show().
 *
 * `canonical_url`, `robots` and `alternates` are the crawler-facing SEO
 * surface. All three are derived output only — they are built from the
 * page's own public_path/canonical_url/is_indexable columns and the
 * configured public base URL, and expose no identifiers, configuration or
 * unpublished data. `canonical_url` is null until an admin gives the page a
 * public path, and `alternates` is then simply empty: the frontend owns its
 * routing, so no URL is ever guessed on its behalf.
 */
class PageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = app()->getLocale();

        // Deliberately a separate query rather than a lookup in the already
        // loaded `sections` relation. That relation is definition-filtered by
        // PageController::show(), but the page-level title/content/SEO
        // fallback must still see a published `content` section even on a page
        // whose definition does not declare one (about-us being the live
        // example). Reading from the loaded collection would silently drop
        // that fallback, so the extra query stays.
        $section = $this->resource->sections()
            ->where('section_key', 'content')
            ->where('status', ContentStatus::Published)
            ->first();

        $data = $section !== null
            ? app(ArrayLocalizer::class)->localize($section->data ?? [], $locale)
            : [];

        return [
            'key' => $this->key,
            'title' => $data['title'] ?? $this->label,
            'content' => $data['body'] ?? null,
            'meta_title' => $this->translated('meta_title', $locale) ?? $data['meta_title'] ?? null,
            'meta_description' => $this->translated('meta_description', $locale) ?? $data['meta_description'] ?? null,
            'canonical_url' => $this->resource->resolvedPublicUrl($locale),
            'robots' => [
                'index' => LocalizedSeo::indexable($this->resource, $locale),
                'follow' => true,
            ],
            'alternates' => collect($this->resource->alternateUrls())
                ->map(fn (string $url, string $hreflang): array => ['hreflang' => $hreflang, 'url' => $url])
                ->values()
                ->all(),
            'banner_url' => PublicMediaUrl::make($this->getFirstMedia('banner')?->getFullUrl()),
            'published_at' => $this->published_at?->toIso8601String(),
            'sections' => $this->sections(),
        ];
    }

    private function sections(): ResourceCollection
    {
        return PageSectionResource::collection($this->resource->sections);
    }

    /**
     * A translatable page column for the request locale, or null when the
     * column has no value at all — so the caller can fall back to the
     * `content` section. Spatie returns '' for a missing locale, which would
     * otherwise mask that fallback.
     */
    private function translated(string $attribute, string $locale): ?string
    {
        $value = $this->resource->getTranslation($attribute, $locale);

        return filled($value) ? $value : null;
    }
}
