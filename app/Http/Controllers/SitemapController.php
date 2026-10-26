<?php

namespace App\Http\Controllers;

use App\Models\Journey;
use App\Models\Page;
use App\Models\Setting;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\Tags\Url;

/**
 * The public, unauthenticated crawler surface: /sitemap.xml and /robots.txt.
 *
 * Both are generated here rather than shipped as static files under public/
 * so they stay in step with what the admin actually configures per page. The
 * URLs they emit are built against config('seo.public_base_url') — the
 * domain the frontend is served on — not APP_URL, because that is the domain
 * search engines index.
 *
 * Nothing here reads request input, so neither endpoint can be steered by a
 * crawler; both are pure functions of published page rows plus one setting.
 *
 * Journeys are listed alongside the Website Content pages: each published,
 * indexable journey is one <loc> at /journeys/{slug}. They carry no
 * hreflang alternates because the frontend serves every language at that
 * same URL — the language is a visitor preference, not a URL segment — so
 * five alternates would all point at one address.
 */
class SitemapController extends Controller
{
    public const ROBOTS_SETTING_KEY = 'seo.robots_txt_body';

    /**
     * Used whenever no robots body has been saved. Deliberately permissive:
     * a site must never fall into a "block everything" state just because
     * nobody has visited the admin screen yet.
     */
    public const DEFAULT_ROBOTS_BODY = "User-agent: *\nAllow: /";

    public const SITEMAP_CACHE_KEY = 'seo.sitemap';

    public function sitemap(): Sitemap
    {
        return Cache::remember(self::SITEMAP_CACHE_KEY, (int) config('seo.sitemap_cache_ttl'), function (): Sitemap {
            $sitemap = Sitemap::create();

            Page::query()
                ->sitemapEligible()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->each(function (Page $page) use ($sitemap): void {
                    // An explicit canonical override is one URL for the whole
                    // page — it is not tied to a locale, so it gets no
                    // hreflang alternates.
                    if (filled($page->canonical_url)) {
                        $sitemap->add(
                            Url::create($page->canonical_url)->setLastModificationDate($page->updated_at)
                        );

                        return;
                    }

                    $alternates = $page->alternateUrls();

                    // One <url> per locale, each cross-linking to the others,
                    // so the localized versions are understood as one page in
                    // several languages rather than as duplicates.
                    foreach ($alternates as $url) {
                        $entry = Url::create($url)->setLastModificationDate($page->updated_at);

                        foreach ($alternates as $locale => $alternateUrl) {
                            $entry->addAlternate($alternateUrl, $locale);
                        }

                        $sitemap->add($entry);
                    }
                });

            Journey::query()
                ->sitemapEligible()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get()
                ->each(function (Journey $journey) use ($sitemap): void {
                    $url = $journey->resolvedPublicUrl();

                    if (filled($url)) {
                        $sitemap->add(
                            Url::create($url)->setLastModificationDate($journey->updated_at)
                        );
                    }
                });

            return $sitemap;
        });
    }

    public function robots(): Response
    {
        $stored = Setting::query()->where('key', self::ROBOTS_SETTING_KEY)->value('value');

        $body = trim((string) $stored);

        if ($body === '') {
            $body = self::DEFAULT_ROBOTS_BODY;
        }

        // The Sitemap: line is always appended rather than stored, so it can
        // never drift from the configured public host or be edited away.
        $content = $body."\n\nSitemap: ".self::sitemapUrl()."\n";

        return response($content, 200, ['Content-Type' => 'text/plain']);
    }

    /** Shared with the admin preview so what an admin sees is what is served. */
    public static function sitemapUrl(): string
    {
        return rtrim((string) config('seo.public_base_url'), '/').'/sitemap.xml';
    }
}
