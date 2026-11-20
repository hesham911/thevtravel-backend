<?php

namespace App\Support\Seo;

use Carbon\CarbonInterface;

/**
 * One <url> the public sitemap will carry.
 *
 * Plain, serializable data rather than a Spatie Url object: the same value is
 * cached, rendered as XML by SitemapController and counted by the admin's
 * sitemap panel, and only one of those three wants an XML writer. Nothing
 * here is request-derived, so an entry can never be steered by a crawler.
 */
final class SitemapEntry
{
    public const SOURCE_PAGE = 'page';

    public const SOURCE_JOURNEY = 'journey';

    /**
     * @param  string  $source  self::SOURCE_* — which kind of record put this URL in the sitemap.
     * @param  string  $label  The record's own identifier (a page key, a journey slug), for the admin preview only.
     * @param  string|null  $locale  The language this URL serves, or null where the URL is not per-language
     *                               (only used when localized URLs are disabled).
     * @param  array<string, string>  $alternates  hreflang => URL, empty where the page has only one.
     */
    public function __construct(
        public readonly string $source,
        public readonly string $label,
        public readonly string $url,
        public readonly ?CarbonInterface $lastModified = null,
        public readonly ?string $locale = null,
        public readonly array $alternates = [],
    ) {}
}
