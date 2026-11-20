<?php

namespace Tests\Feature;

use App\Models\Journey;
use App\Models\Page;
use App\Models\PageSection;
use App\Support\Seo\SitemapContents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocalizedSeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['seo.localized_urls' => true, 'seo.public_base_url' => 'https://thevtravel.com']);
    }

    public function test_journey_api_and_sitemap_share_real_translations_and_fallback_policy(): void
    {
        $this->assertSame(0, SitemapContents::cached()->count());
        $journey = Journey::factory()->create([
            'slug' => 'newly-published-journey',
            'title' => ['en' => 'Nile journey', 'uk' => 'Подорож Нілом'],
            'short_description' => ['en' => 'A private journey', 'uk' => 'Приватна подорож'],
            'meta_title' => ['en' => 'Nile journey SEO', 'uk' => 'Подорож SEO'],
            'meta_description' => ['en' => 'English description', 'uk' => 'Український опис'],
        ]);
        Journey::factory()->draft()->create(['slug' => 'private-draft']);

        $this->getJson('/api/public/journeys/newly-published-journey?lang=uk')->assertOk()
            ->assertJsonPath('data.details_path', '/uk/journeys/newly-published-journey')
            ->assertJsonPath('data.seo.meta_title', 'Подорож SEO')
            ->assertJsonPath('data.seo.canonical_url', 'https://thevtravel.com/uk/journeys/newly-published-journey')
            ->assertJsonPath('data.seo.is_indexable', true)
            ->assertJsonCount(2, 'data.seo.alternates');
        $this->getJson('/api/public/journeys/newly-published-journey?lang=zh')->assertOk()
            ->assertJsonPath('data.seo.canonical_url', 'https://thevtravel.com/en/journeys/newly-published-journey')
            ->assertJsonPath('data.seo.is_indexable', false);
        $this->getJson('/api/public/journeys/private-draft?lang=uk')->assertNotFound();

        $response = $this->get('/sitemap.xml')->assertOk();
        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);
        $this->assertCount(2, $xml->url);
        $this->assertStringNotContainsString('/zh/journeys/', $response->getContent());
        $this->assertStringNotContainsString('private-draft', $response->getContent());
        $this->assertSame(['en' => 1, 'uk' => 1], array_filter(SitemapContents::cached()->countsByLocale()));

        $journey->update(['overview' => ['en' => 'A meaningful English overview']]);
        $this->getJson('/api/public/journeys/newly-published-journey?lang=uk')->assertOk()
            ->assertJsonPath('data.seo.is_indexable', false)
            ->assertJsonPath('data.seo.canonical_url', 'https://thevtravel.com/en/journeys/newly-published-journey');
        $this->assertSame(1, SitemapContents::cached()->count());

        $journey->update(['is_indexable' => false]);
        $this->assertSame(0, SitemapContents::cached()->count());
    }

    public function test_cms_shared_path_ignores_legacy_paths_and_requires_stored_primary_content(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'public_path' => ['en' => '/about', 'uk' => '/old-translated-path'],
            'meta_title' => ['en' => 'About', 'uk' => 'Про нас'],
            'meta_description' => ['en' => 'About our team', 'uk' => 'Про нашу команду'],
        ]);
        $section = PageSection::factory()->for($page)->create([
            'section_key' => 'hero',
            'data' => ['title' => ['en' => 'Our team', 'uk' => 'Наша команда'], 'body' => ['en' => 'Meet our team', 'uk' => 'Наша історія']],
        ]);

        $this->getJson('/api/public/pages/about-us?lang=uk')->assertOk()
            ->assertJsonPath('data.canonical_url', 'https://thevtravel.com/uk/about')
            ->assertJsonPath('data.robots.index', true)
            ->assertJsonCount(2, 'data.alternates');
        $this->getJson('/api/public/pages/about-us?lang=ar')->assertOk()
            ->assertJsonPath('data.canonical_url', 'https://thevtravel.com/en/about')
            ->assertJsonPath('data.robots.index', true);
        $this->assertSame('/old-translated-path', $page->fresh()->getTranslations('public_path')['uk']);
        $this->assertSame(2, SitemapContents::cached()->count());

        $section->update(['data' => ['title' => ['en' => 'Our team'], 'body' => ['en' => 'Meet our team']]]);
        $this->assertSame(1, SitemapContents::cached()->count());
        $this->getJson('/api/public/pages/about-us?lang=uk')->assertOk()->assertJsonPath('data.robots.index', false);
    }

    public function test_external_canonical_private_paths_and_duplicates_are_not_listed(): void
    {
        Page::factory()->create(['public_path' => ['en' => '/admin/users']]);
        Page::factory()->create(['public_path' => ['en' => '/nonexistent-page']]);
        Journey::factory()->create(['canonical_url' => 'https://elsewhere.test/override']);
        Page::factory()->count(2)->create(['public_path' => ['en' => '/contact']]);

        $contents = SitemapContents::build();

        $this->assertSame(1, $contents->count());
        $this->assertSame('https://thevtravel.com/en/contact', $contents->entries[0]->url);
        $this->assertCount(3, $contents->errors);
        $this->assertNotEmpty($contents->warnings);
    }
}
