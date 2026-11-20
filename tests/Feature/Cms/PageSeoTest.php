<?php

namespace Tests\Feature\Cms;

use App\Enums\ContentStatus;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The reusable page-level SEO mechanics: eligibility, URL resolution and
 * hreflang alternates.
 *
 * Everything here is derived from the page's own columns and the configured
 * public base URL — there is no page inventory and no hardcoded host.
 */
class PageSeoTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Turn on localized public URLs for one test.
     *
     * The site does not use them — it serves one URL per page — but the
     * capability stays covered so that switching to locale-prefixed URLs is
     * a configuration change against tested behaviour rather than a rewrite.
     */
    private function withLocalizedUrls(): void
    {
        config(['seo.localized_urls' => true]);
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('seo.public_base_url'), '/');
    }

    // ── Schema ────────────────────────────────────────────────────────────

    public function test_the_new_seo_columns_default_permissively(): void
    {
        $page = Page::factory()->create(['key' => 'home'])->fresh();

        $this->assertNull($page->public_path);
        $this->assertNull($page->canonical_url);
        $this->assertTrue($page->is_indexable);
        $this->assertTrue($page->include_in_sitemap);
    }

    public function test_meta_columns_remain_translatable_json(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'meta_title' => ['en' => 'Home', 'ar' => 'الرئيسية'],
            'meta_description' => ['en' => 'Description', 'ar' => 'وصف'],
        ])->fresh();

        $this->assertSame('Home', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('الرئيسية', $page->getTranslation('meta_title', 'ar'));
        $this->assertSame('وصف', $page->getTranslation('meta_description', 'ar'));
    }

    public function test_public_path_is_translatable(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about', 'ar' => '/ar/about'],
        ])->fresh();

        $this->assertSame('/en/about', $page->getTranslation('public_path', 'en'));
        $this->assertSame('/ar/about', $page->getTranslation('public_path', 'ar'));
    }

    // ── resolvedPublicUrl() ───────────────────────────────────────────────

    public function test_resolved_public_url_is_absolute_per_locale(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about', 'ar' => '/ar/about'],
        ]);

        $this->assertSame($this->baseUrl().'/en/about', $page->resolvedPublicUrl('en'));
        $this->assertSame($this->baseUrl().'/en/about', $page->resolvedPublicUrl('ar'));
    }

    public function test_resolved_public_url_defaults_to_the_active_locale(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about', 'ar' => '/ar/about'],
        ]);

        app()->setLocale('ar');

        $this->assertSame($this->baseUrl().'/en/about', $page->resolvedPublicUrl());
    }

    /**
     * The site serves every language at one address — the visitor's language
     * is a preference, not a URL segment — so the default locale's path IS
     * this page's canonical URL in a language that has none of its own.
     * Returning null here would leave every non-English rendering of the site
     * with no canonical tag at all.
     */
    public function test_resolved_public_url_falls_back_to_the_default_locale_path(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about'],
        ]);

        $this->assertSame($this->baseUrl().'/en/about', $page->resolvedPublicUrl('ar'));
    }

    /**
     * The chosen architecture: one URL per page, served in every language,
     * with the language held in a cookie (config `seo.localized_urls`).
     * There is no second address to point an hreflang tag at, so none is
     * advertised — not even a self-referencing one.
     */
    public function test_a_page_advertises_no_alternates_while_the_site_serves_one_url(): void
    {
        config(['seo.localized_urls' => false]);
        $page = Page::factory()->create([
            'key' => 'about-us',
            // Even with a localized path left in the column by an earlier
            // experiment, nothing is advertised: the frontend has no route
            // for it, so publishing it would advertise a 404.
            'public_path' => ['en' => '/about', 'fr' => '/fr/a-propos'],
        ]);

        $this->assertSame([], $page->alternateUrls());
        $this->assertSame($this->baseUrl().'/about', $page->singlePublicUrl());
    }

    /**
     * The fallback is the canonical's alone. An hreflang alternate claims
     * "this URL is the Arabic version", which the English path is not, so
     * alternateUrls() still lists only the locales that really have a path.
     */
    public function test_alternate_urls_do_not_borrow_the_default_locale_path(): void
    {
        $this->withLocalizedUrls();

        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about'],
        ]);

        $this->assertSame(['en' => $this->baseUrl().'/en/about'], $page->alternateUrls());
    }

    public function test_resolved_public_url_is_null_when_there_is_no_path_at_all(): void
    {
        $page = Page::factory()->create(['key' => 'about-us']);

        $this->assertNull($page->resolvedPublicUrl('en'));
    }

    public function test_resolved_public_url_never_doubles_the_separator(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => 'en/about'],
        ]);

        $this->assertSame($this->baseUrl().'/en/about', $page->resolvedPublicUrl('en'));
    }

    public function test_an_explicit_canonical_url_overrides_every_locale(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about', 'ar' => '/ar/about'],
            'canonical_url' => 'https://example.test/canonical',
        ]);

        $this->assertSame('https://example.test/canonical', $page->resolvedPublicUrl('en'));
        $this->assertSame('https://example.test/canonical', $page->resolvedPublicUrl('ar'));
    }

    // ── alternateUrls() ───────────────────────────────────────────────────

    public function test_alternate_urls_omit_fallback_only_locales_even_with_stored_paths(): void
    {
        $this->withLocalizedUrls();

        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about', 'ar' => '/ar/about'],
        ]);

        $this->assertSame([
            'en' => $this->baseUrl().'/en/about',
        ], $page->alternateUrls());
    }

    public function test_alternate_urls_omit_locales_without_a_path(): void
    {
        $this->withLocalizedUrls();

        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about', 'ar' => ''],
        ]);

        $this->assertSame(['en' => $this->baseUrl().'/en/about'], $page->alternateUrls());
    }

    public function test_alternate_urls_ignore_locales_the_site_does_not_serve(): void
    {
        $this->withLocalizedUrls();

        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about', 'es' => '/es/sobre-nosotros'],
        ]);

        $this->assertSame(['en' => $this->baseUrl().'/en/about'], $page->alternateUrls());
    }

    public function test_alternate_urls_are_empty_when_the_page_has_no_public_path(): void
    {
        $this->assertSame([], Page::factory()->create(['key' => 'about-us'])->alternateUrls());
    }

    // ── scopeSitemapEligible() ────────────────────────────────────────────

    public function test_sitemap_eligible_selects_only_publishable_indexable_included_pages(): void
    {
        $eligible = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en'],
        ]);

        Page::factory()->create([
            'key' => 'noindex',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/noindex'],
            'is_indexable' => false,
        ]);

        Page::factory()->create([
            'key' => 'excluded',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/excluded'],
            'include_in_sitemap' => false,
        ]);

        Page::factory()->draft()->create([
            'key' => 'draft',
            'public_path' => ['en' => '/en/draft'],
        ]);

        Page::factory()->create([
            'key' => 'no-path',
            'status' => ContentStatus::Published,
        ]);

        $this->assertSame([$eligible->id], Page::query()->sitemapEligible()->pluck('id')->all());
    }

    public function test_a_page_with_only_a_canonical_url_is_still_eligible(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'canonical_url' => 'https://example.test/canonical',
        ]);

        $this->assertSame([$page->id], Page::query()->sitemapEligible()->pluck('id')->all());
    }

    public function test_sitemap_eligible_excludes_soft_deleted_pages(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en'],
        ]);

        $page->delete();

        $this->assertSame([], Page::query()->sitemapEligible()->pluck('id')->all());
    }

    // ── Phase 0 behaviour that must survive ───────────────────────────────

    public function test_published_at_is_still_stamped_once_and_never_moved(): void
    {
        $page = Page::factory()->draft()->create(['key' => 'home']);

        $this->assertNull($page->published_at);

        $page->update(['status' => ContentStatus::Published]);
        $stampedAt = $page->fresh()->published_at;

        $this->assertNotNull($stampedAt);

        $this->travel(1)->days();
        $page->update(['public_path' => ['en' => '/en'], 'is_indexable' => false]);

        $this->assertTrue($stampedAt->equalTo($page->fresh()->published_at));
    }
}
