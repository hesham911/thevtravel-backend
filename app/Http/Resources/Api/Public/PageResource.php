<?php

namespace App\Http\Resources\Api\Public;

use App\Enums\ContentStatus;
use App\Services\Localization\ArrayLocalizer;
use App\Services\Pages\ProjectsPageCatalog;
use App\Services\Pages\ServicesPageCatalog;
use App\Support\Media\PublicMediaUrl;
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
 *
 * The Services page adds two page-level keys after `sections` — the
 * category cards and the paginated `services` list — when
 * PageController hands it a ServicesPageCatalog (see withServicesCatalog()).
 * The Projects page similarly adds a paginated `projects` key from its
 * ProjectsPageCatalog. They are page-level dynamic data, not CMS sections.
 * The Services catalog is shared with its editorial categories wrapper so
 * its default key does not trigger another query. No other page gets these
 * keys, and this resource never queries either business module on its own.
 */
class PageResource extends JsonResource
{
    private ?ServicesPageCatalog $servicesCatalog = null;

    private ?ProjectsPageCatalog $projectsCatalog = null;

    public function withServicesCatalog(ServicesPageCatalog $catalog): static
    {
        $this->servicesCatalog = $catalog;

        return $this;
    }

    public function withProjectsCatalog(ProjectsPageCatalog $catalog): static
    {
        $this->projectsCatalog = $catalog;

        return $this;
    }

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
                'index' => (bool) ($this->resource->is_indexable ?? true),
                'follow' => true,
            ],
            'alternates' => collect($this->resource->alternateUrls())
                ->map(fn (string $url, string $hreflang): array => ['hreflang' => $hreflang, 'url' => $url])
                ->values()
                ->all(),
            'banner_url' => PublicMediaUrl::make($this->getFirstMedia('banner')?->getFullUrl()),
            'published_at' => $this->published_at?->toIso8601String(),
            'sections' => $this->sections(),
            ...($this->servicesCatalog === null ? [] : [
                'categories' => $this->servicesCatalog->categoriesPayload($request),
                'services' => $this->servicesCatalog->servicesPayload(),
            ]),
            ...($this->projectsCatalog === null ? [] : [
                'projects' => $this->projectsCatalog->projectsPayload(),
            ]),
        ];
    }

    private function sections(): ResourceCollection
    {
        $sections = PageSectionResource::collection($this->resource->sections);

        if ($this->servicesCatalog !== null) {
            $sections->collection->each->withServiceCategoryCards($this->servicesCatalog->categories);
        }

        return $sections;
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
