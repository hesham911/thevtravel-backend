<?php

namespace App\Services\Pages;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Services\Localization\ArrayLocalizer;
use App\Support\Seo\MetaDescription;

/**
 * The page-level editorial/SEO fields appended to GET /api/jobs. They come
 * from the ONE `jobs` Website Content page — hero section for title/body,
 * pages.meta_title/meta_description for SEO — never from a JobPosting, and
 * the JobPosting query itself is untouched by this class.
 *
 * Not routed through LandingContentCache: /api/jobs is paginated and
 * searchable, so it is deliberately uncached (see that class), and one
 * extra page lookup per request is the whole cost.
 */
final class JobsListingPageContent
{
    public const PAGE_KEY = 'jobs';

    public function __construct(private readonly ArrayLocalizer $localizer) {}

    /** @return array{title: ?string, content: ?string, meta_title: ?string, meta_description: ?string} */
    public function payload(?string $locale = null): array
    {
        $locale ??= app()->getLocale();

        $page = Page::query()
            ->where('key', self::PAGE_KEY)
            ->where('status', ContentStatus::Published)
            ->with(['sections' => fn ($query) => $query
                ->where('section_key', 'hero')
                ->where('status', ContentStatus::Published)])
            ->first();

        if ($page === null) {
            return ['title' => null, 'content' => null, 'meta_title' => null, 'meta_description' => null];
        }

        $hero = $this->localizer->localize($page->sections->first()?->data ?? [], $locale);

        $title = $this->filled($hero['title'] ?? null) ?? $page->label;
        $content = $this->filled($hero['body'] ?? null);

        return [
            'title' => $title,
            'content' => $content,
            'meta_title' => $this->filled($page->getTranslation('meta_title', $locale)) ?? $title,
            'meta_description' => $this->filled($page->getTranslation('meta_description', $locale))
                ?? MetaDescription::fromText($content),
        ];
    }

    /** Spatie returns '' for a missing locale; treat that as absent so fallbacks apply. */
    private function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
