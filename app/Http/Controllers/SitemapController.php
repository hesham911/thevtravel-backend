<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\Seo\SitemapContents;
use Illuminate\Http\Response;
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
 * Published localized URLs and reciprocal alternates are selected by SitemapContents.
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

    /**
     * Kept as the public name of the sitemap's cache entry, which several
     * admin screens forget when they save. SitemapContents owns the value.
     */
    public const SITEMAP_CACHE_KEY = SitemapContents::CACHE_KEY;

    /**
     * What is listed, and in which languages, is decided by SitemapContents —
     * shared with the admin's sitemap panel so the two can never disagree.
     * This method only turns that into XML.
     */
    public function sitemap(): Sitemap
    {
        $sitemap = Sitemap::create();

        foreach (SitemapContents::cached()->entries as $entry) {
            $url = Url::create($entry->url)->setLastModificationDate($entry->lastModified);

            foreach ($entry->alternates as $locale => $alternateUrl) {
                $url->addAlternate($alternateUrl, $locale);
            }

            $sitemap->add($url);
        }

        return $sitemap;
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
