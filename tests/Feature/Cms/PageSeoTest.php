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
            'public_path' => ['en' => '/en/about-us', 'ar' => '/ar/about-us'],
        ])->fresh();

        $this->assertSame('/en/about-us', $page->getTranslation('public_path', 'en'));
        $this->assertSame('/ar/about-us', $page->getTranslation('public_path', 'ar'));
    }

    // ── resolvedPublicUrl() ───────────────────────────────────────────────

    public function test_resolved_public_url_is_absolute_per_locale(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about-us', 'ar' => '/ar/about-us'],
        ]);

        $this->assertSame($this->baseUrl().'/en/about-us', $page->resolvedPublicUrl('en'));
        $this->assertSame($this->baseUrl().'/ar/about-us', $page->resolvedPublicUrl('ar'));
    }

    public function test_resolved_public_url_defaults_to_the_active_locale(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about-us', 'ar' => '/ar/about-us'],
        ]);

        app()->setLocale('ar');

        $this->assertSame($this->baseUrl().'/ar/about-us', $page->resolvedPublicUrl());
    }

    public function test_resolved_public_url_is_null_when_the_locale_has_no_path(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about-us'],
        ]);

        $this->assertNull($page->resolvedPublicUrl('ar'));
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
            'public_path' => ['en' => 'en/about-us'],
        ]);

        $this->assertSame($this->baseUrl().'/en/about-us', $page->resolvedPublicUrl('en'));
    }

    public function test_an_explicit_canonical_url_overrides_every_locale(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about-us', 'ar' => '/ar/about-us'],
            'canonical_url' => 'https://example.test/canonical',
        ]);

        $this->assertSame('https://example.test/canonical', $page->resolvedPublicUrl('en'));
        $this->assertSame('https://example.test/canonical', $page->resolvedPublicUrl('ar'));
    }

    // ── alternateUrls() ───────────────────────────────────────────────────

    public function test_alternate_urls_cover_every_supported_locale(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about-us', 'ar' => '/ar/about-us'],
        ]);

        $this->assertSame([
            'ar' => $this->baseUrl().'/ar/about-us',
            'en' => $this->baseUrl().'/en/about-us',
        ], $page->alternateUrls());
    }

    public function test_alternate_urls_omit_locales_without_a_path(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about-us', 'ar' => ''],
        ]);

        $this->assertSame(['en' => $this->baseUrl().'/en/about-us'], $page->alternateUrls());
    }

    public function test_alternate_urls_ignore_locales_the_site_does_not_serve(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/en/about-us', 'es' => '/es/sobre-nosotros'],
        ]);

        $this->assertSame(['en' => $this->baseUrl().'/en/about-us'], $page->alternateUrls());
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
