<?php

namespace Tests\Feature\Sitemap;

use App\Enums\ContentStatus;
use App\Http\Controllers\SitemapController;
use App\Models\Journey;
use App\Models\Page;
use App\Support\Seo\SitemapContents;
use App\Support\Seo\SitemapEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * What /sitemap.xml contains, as the object both the public endpoint and the
 * admin's sitemap panel read.
 *
 * StaticSitemapTest already covers the rendered XML. This covers the parts
 * only the panel can see — the per-source and per-language counts an
 * administrator is shown, and the reason a flagged record is missing — so
 * those numbers cannot drift away from what is actually served.
 */
class SitemapContentsTest extends TestCase
{
    use RefreshDatabase;

    private function baseUrl(): string
    {
        return rtrim((string) config('seo.public_base_url'), '/');
    }

    private function publishedPage(array $attributes = []): Page
    {
        return Page::factory()->create([
            'status' => ContentStatus::Published,
            'is_indexable' => true,
            'include_in_sitemap' => true,
            ...$attributes,
        ]);
    }

    /**
     * The site's own shape: one URL per page, served in every language, so a
     * page is one entry with no locale and no alternates however many
     * localized paths happen to sit in its column.
     */
    public function test_a_page_is_one_entry_while_the_site_serves_one_url(): void
    {
        config(['seo.localized_urls' => false]);
        $this->publishedPage([
            'key' => 'about-us',
            'public_path' => ['en' => '/about', 'fr' => '/a-propos'],
        ]);

        $contents = SitemapContents::build();

        $this->assertSame(1, $contents->count());
        $this->assertSame($this->baseUrl().'/about', $contents->entries[0]->url);
        $this->assertNull($contents->entries[0]->locale);
        $this->assertSame([], $contents->entries[0]->alternates);
        $this->assertSame([], array_filter($contents->countsByLocale()));
    }

    /**
     * A page flagged for the sitemap whose default-language path is missing
     * has no address at all, and is reported rather than silently dropped.
     */
    public function test_a_page_with_only_a_non_default_path_is_reported_as_an_error(): void
    {
        $this->publishedPage(['key' => 'about-us', 'public_path' => ['fr' => '/a-propos']]);

        $contents = SitemapContents::build();

        $this->assertSame(0, $contents->count());
        $this->assertCount(1, $contents->errors);
        $this->assertStringContainsString('about-us', $contents->errors[0]);
    }

    public function test_a_page_excludes_fallback_only_locales_even_with_legacy_paths(): void
    {
        config(['seo.localized_urls' => true]);

        $this->publishedPage([
            'key' => 'about-us',
            'public_path' => ['en' => '/about', 'fr' => '/a-propos'],
        ]);

        $contents = SitemapContents::build();

        $this->assertSame(1, $contents->count());
        $this->assertSame(['en' => 1], array_filter($contents->countsByLocale()));
        $this->assertSame(
            [$this->baseUrl().'/en/about'],
            array_map(fn (SitemapEntry $entry): string => $entry->url, $contents->entries),
        );
    }

    /**
     * Every localized entry cross-links to the others so a crawler reads them
     * as one page in several languages. With a single language there is
     * nothing to cross-link to, and a self-referencing alternate says nothing.
     */
    public function test_entries_carry_eligible_alternates_and_the_english_default(): void
    {
        config(['seo.localized_urls' => true]);

        $this->publishedPage(['key' => 'faq', 'public_path' => ['en' => '/faq', 'de' => '/faq-de']]);
        $this->publishedPage(['key' => 'contact-us', 'public_path' => ['en' => '/contact']]);

        $entries = collect(SitemapContents::build()->entries)->keyBy->url;

        $this->assertCount(2, $entries[$this->baseUrl().'/en/faq']->alternates);
        $this->assertSame(['en' => $this->baseUrl().'/en/contact', 'x-default' => $this->baseUrl().'/en/contact'], $entries[$this->baseUrl().'/en/contact']->alternates);
    }

    /**
     * A canonical override is one URL for the whole page, not a per-language
     * one, so it carries no locale and no alternates.
     */
    public function test_a_different_canonical_override_excludes_localized_entries(): void
    {
        config(['seo.localized_urls' => true]);

        $this->publishedPage([
            'key' => 'home',
            'public_path' => ['en' => '/', 'fr' => '/fr'],
            'canonical_url' => 'https://example.test/landing',
        ]);

        $contents = SitemapContents::build();

        $this->assertSame(0, $contents->count());
        $this->assertNotEmpty($contents->warnings);
        $this->assertSame([], array_filter($contents->countsByLocale()));
    }

    /**
     * A page an administrator ticked for the sitemap but never gave a path is
     * silently absent from the XML. The panel has to be able to say so, or
     * nothing anywhere explains why the page never appears.
     */
    public function test_a_page_flagged_for_the_sitemap_with_no_path_is_reported_as_an_error(): void
    {
        $this->publishedPage(['key' => 'about-us', 'public_path' => null]);

        $contents = SitemapContents::build();

        $this->assertSame(0, $contents->count());
        $this->assertCount(1, $contents->errors);
        $this->assertStringContainsString('about-us', $contents->errors[0]);
    }

    public function test_counts_are_split_by_source(): void
    {
        $this->publishedPage(['key' => 'home', 'public_path' => ['en' => '/']]);
        Journey::factory()->create([
            'slug' => 'nile-cruise',
            'status' => ContentStatus::Published,
            'is_indexable' => true,
            'include_in_sitemap' => true,
        ]);

        $counts = SitemapContents::build()->countsBySource();

        $this->assertSame(1, $counts[SitemapEntry::SOURCE_PAGE]);
        $this->assertSame(1, $counts[SitemapEntry::SOURCE_JOURNEY]);
    }

    public function test_unpublished_and_excluded_records_never_reach_the_contents(): void
    {
        $this->publishedPage(['key' => 'home', 'public_path' => ['en' => '/']]);
        $this->publishedPage(['key' => 'draft', 'public_path' => ['en' => '/draft'], 'status' => ContentStatus::Draft]);
        $this->publishedPage(['key' => 'hidden', 'public_path' => ['en' => '/hidden'], 'is_indexable' => false]);
        $this->publishedPage(['key' => 'unlisted', 'public_path' => ['en' => '/unlisted'], 'include_in_sitemap' => false]);

        $urls = array_map(fn (SitemapEntry $entry): string => $entry->url, SitemapContents::build()->entries);

        $this->assertSame([$this->baseUrl().'/en'], $urls);
    }

    public function test_the_cache_is_used_and_can_be_forgotten(): void
    {
        $this->publishedPage(['key' => 'home', 'public_path' => ['en' => '/']]);

        $this->assertFalse(SitemapContents::isCached());
        $this->assertSame(1, SitemapContents::cached()->count());
        $this->assertTrue(SitemapContents::isCached());

        // Publishing a page invalidates the cached listing automatically.
        $this->publishedPage(['key' => 'faq', 'public_path' => ['en' => '/faq']]);
        $this->assertSame(2, SitemapContents::cached()->count());

        SitemapContents::forget();

        $this->assertFalse(SitemapContents::isCached());
        $this->assertSame(2, SitemapContents::cached()->count());
    }

    /** The controller's published constant must keep naming the same entry. */
    public function test_the_controller_cache_key_is_the_contents_cache_key(): void
    {
        $this->publishedPage(['key' => 'home', 'public_path' => ['en' => '/']]);

        SitemapContents::cached();

        $this->assertTrue(Cache::has(SitemapController::SITEMAP_CACHE_KEY));
    }
}
