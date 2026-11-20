<?php

namespace Tests\Feature;

use App\Models\Page;
use App\Models\PageSection;
use App\Services\Landing\LandingContentCache;
use App\Support\Localization\PublicLocales;
use App\Support\Seo\SitemapContents;
use Database\Seeders\ContactUsSeeder;
use Database\Seeders\LegalPagesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContentHandoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_contact_neutral_email_labels_do_not_exclude_translated_pages(): void
    {
        config(['seo.public_base_url' => 'https://thevtravel.com']);
        $this->seed(ContactUsSeeder::class);
        foreach (PublicLocales::all() as $locale) {
            $this->getJson('/api/public/pages/contact-us?lang='.$locale)->assertOk()
                ->assertJsonPath('data.robots.index', true)
                ->assertJsonPath('data.canonical_url', 'https://thevtravel.com/'.$locale.'/contact')
                ->assertJsonCount(6, 'data.alternates');
        }
        $this->assertSame(6, SitemapContents::build()->count());

        $section = PageSection::query()->where('section_key', 'hero')->firstOrFail();
        $data = $section->data;
        unset($data['title']['fr']);
        $section->update(['data' => $data]);
        $this->getJson('/api/public/pages/contact-us?lang=fr')->assertOk()->assertJsonPath('data.robots.index', false);
        $this->assertSame(5, SitemapContents::build()->count());
    }

    public function test_legal_drafts_are_editable_translated_and_excluded_from_indexing(): void
    {
        $this->seed(LegalPagesSeeder::class);
        foreach (['privacy-policy', 'terms-and-conditions'] as $key) {
            $page = Page::query()->where('key', $key)->firstOrFail();
            $section = $page->sections()->firstOrFail();
            foreach (PublicLocales::all() as $locale) {
                $this->assertStringContainsString('[REVIEW:', $section->data['body'][$locale]);
                $this->getJson('/api/public/pages/'.$key.'?lang='.$locale)->assertOk()->assertJsonPath('data.robots.index', false);
            }
            $this->assertFalse($page->include_in_sitemap);
        }
        $this->assertSame(0, SitemapContents::build()->count());
    }

    public function test_arabic_is_retired_publicly_but_remains_a_recognised_stored_locale(): void
    {
        $this->assertSame(['en', 'fr', 'de', 'ru', 'zh', 'uk'], PublicLocales::all());
        $this->assertFalse(PublicLocales::supports('ar'));
        $this->assertTrue(PublicLocales::isStoredLocale('ar'));
    }

    public function test_upstream_crawler_aliases_share_the_public_generators(): void
    {
        config(['seo.public_base_url' => 'https://thevtravel.com']);
        $robots = $this->get('/seo/robots')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertSame($this->get('/robots.txt')->getContent(), $robots->getContent());
        $this->assertStringContainsString('Sitemap: https://thevtravel.com/sitemap.xml', $robots->getContent());
        $sitemap = $this->get('/seo/sitemap')->assertOk()->assertHeader('Content-Type', 'text/xml; charset=UTF-8');
        $this->assertSame($this->get('/sitemap.xml')->getContent(), $sitemap->getContent());
    }

    public function test_cms_saves_invalidate_cached_content_in_every_public_language(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        $section = PageSection::factory()->for($page)->create(['section_key' => 'journeys_hero']);
        $cache = app(LandingContentCache::class);
        foreach (PublicLocales::all() as $locale) {
            app()->setLocale($locale);
            $this->assertSame('original', $cache->remember('home', fn (): string => 'original'));
        }
        $section->touch();
        foreach (PublicLocales::all() as $locale) {
            app()->setLocale($locale);
            $this->assertSame('updated', $cache->remember('home', fn (): string => 'updated'));
        }
    }

    public function test_reseeding_backfills_missing_item_button_translations_without_replacing_edits(): void
    {
        $this->seed(ContactUsSeeder::class);
        $item = PageSection::where('section_key', 'methods')->firstOrFail()->items()->where('sort_order', 1)->firstOrFail();
        $data = $item->data;
        unset($data['subtitle']['uk']);
        $data['subtitle']['fr'] = 'Libellé relu';
        $item->update(['data' => $data]);
        $this->seed(ContactUsSeeder::class);
        $this->assertSame('Відкрити WhatsApp', $item->fresh()->data['subtitle']['uk']);
        $this->assertSame('Libellé relu', $item->fresh()->data['subtitle']['fr']);
    }
}
