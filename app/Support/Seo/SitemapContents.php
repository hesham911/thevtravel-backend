<?php

namespace App\Support\Seo;

use App\Enums\ContentStatus;
use App\Models\Journey;
use App\Models\Page;
use App\Support\Localization\PublicLocales;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * Everything the public sitemap contains, and when it was worked out.
 *
 * The single source of truth for what /sitemap.xml lists. SitemapController
 * renders these entries as XML; the admin's sitemap panel counts and previews
 * the very same object, so what an administrator is shown can never drift
 * from what a crawler is served. That is the whole reason this is a separate
 * class rather than logic inside the controller.
 *
 * What is and is not listed is decided entirely by the two sitemapEligible
 * scopes — published, indexable, flagged for the sitemap, and with somewhere
 * to point. Nothing here reads request input, so neither the sitemap nor this
 * panel can be steered by a crawler, and no private, draft, administrative,
 * authentication or checkout URL can reach either: the only URLs that exist
 * here are the public paths an administrator entered for a published page and
 * the public slugs of published journeys.
 */
final class SitemapContents
{
    public const CACHE_KEY = 'seo.sitemap.localized.v1';

    /**
     * @param  list<SitemapEntry>  $entries
     * @param  list<string>  $warnings
     * @param  list<string>  $errors  Records that are flagged for the sitemap but could not
     *                                contribute a URL, stated so an administrator can fix them
     *                                rather than wonder why a page is missing.
     */
    private function __construct(
        public readonly array $entries,
        public readonly array $errors,
        public readonly CarbonImmutable $generatedAt,
        public readonly array $warnings = [],
    ) {}

    /** The cached contents, generating them on first use or after the TTL. */
    public static function cached(): self
    {
        return Cache::remember(
            self::CACHE_KEY,
            (int) config('seo.sitemap_cache_ttl'),
            static fn (): self => self::build(),
        );
    }

    /** Drops the cache so the next request regenerates from current content. */
    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** Whether a generated sitemap is currently held in the cache. */
    public static function isCached(): bool
    {
        return Cache::has(self::CACHE_KEY);
    }

    public static function build(): self
    {
        $entries = [];
        $errors = [];

        $seen = [];
        $warnings = [];

        $groups = [
            SitemapEntry::SOURCE_PAGE => Page::query()->sitemapEligible()->with('sections.items')->orderBy('sort_order')->orderBy('id')->get(),
            SitemapEntry::SOURCE_JOURNEY => Journey::query()->sitemapEligible()->orderBy('sort_order')->orderBy('id')->get(),
        ];

        foreach ($groups as $source => $records) {
            foreach ($records as $record) {
                $label = $record instanceof Page ? $record->key : $record->slug;
                if (LocalizedSeo::path($record) === null) {
                    $errors[] = "{$source} [{$label}] has no safe shared public path.";

                    continue;
                }

                $alternates = $record->alternateUrls();
                $urls = config('seo.localized_urls') ? $alternates : ['en' => LocalizedSeo::url($record, 'en')];
                if (config('seo.localized_urls')) {
                    $missing = array_diff(PublicLocales::all(), array_keys($alternates));
                    if ($missing !== []) {
                        $warnings[] = "{$source} [{$label}]: not eligible for indexing in ".implode(', ', $missing).'. Check stored primary translations and canonical overrides.';
                    }
                }
                if (isset($alternates['en'])) {
                    $alternates['x-default'] = $alternates['en'];
                }

                $lastModified = $record->updated_at;
                if ($record instanceof Page) {
                    foreach ($record->sections->where('status', ContentStatus::Published) as $section) {
                        $dates = [$section->updated_at, ...$section->items->where('status', ContentStatus::Published)->pluck('updated_at')->all()];
                        foreach ($dates as $date) {
                            if ($date !== null && ($lastModified === null || $date->greaterThan($lastModified))) {
                                $lastModified = $date;
                            }
                        }
                    }
                }

                foreach ($urls as $locale => $url) {
                    if (isset($seen[$url])) {
                        $errors[] = "Duplicate public URL: {$url}";

                        continue;
                    }
                    $seen[$url] = true;
                    $entries[] = new SitemapEntry(
                        $source,
                        (string) $label,
                        $url,
                        $lastModified,
                        config('seo.localized_urls') ? $locale : null,
                        $alternates,
                    );
                }
            }
        }

        return new self($entries, $errors, CarbonImmutable::now(), $warnings);
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /**
     * How many URLs each kind of record contributed, so the panel can say
     * "8 pages, 37 journeys" rather than one opaque total.
     *
     * @return array<string, int>
     */
    public function countsBySource(): array
    {
        $counts = [SitemapEntry::SOURCE_PAGE => 0, SitemapEntry::SOURCE_JOURNEY => 0];

        foreach ($this->entries as $entry) {
            $counts[$entry->source] = ($counts[$entry->source] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * How many URLs each language has. A locale with none is simply absent —
     * it is the honest answer, and it is exactly what an administrator needs
     * to see before assuming a language is published.
     *
     * @return array<string, int>
     */
    public function countsByLocale(): array
    {
        $counts = array_fill_keys(PublicLocales::all(), 0);

        foreach ($this->entries as $entry) {
            if ($entry->locale === null) {
                continue;
            }

            $counts[$entry->locale] = ($counts[$entry->locale] ?? 0) + 1;
        }

        ksort($counts);

        return $counts;
    }

    /** The most recent lastmod across every entry, or null when nothing is listed. */
    public function latestModification(): ?CarbonImmutable
    {
        $latest = null;

        foreach ($this->entries as $entry) {
            if ($entry->lastModified === null) {
                continue;
            }

            $candidate = CarbonImmutable::instance($entry->lastModified);

            if ($latest === null || $candidate->greaterThan($latest)) {
                $latest = $candidate;
            }
        }

        return $latest;
    }
}
