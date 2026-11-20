<?php

namespace Tests\Feature\Sitemap;

use App\Enums\ContentStatus;
use App\Enums\SettingValueType;
use App\Http\Controllers\SitemapController;
use App\Models\Page;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public crawler surface: /sitemap.xml and /robots.txt.
 *
 * Every URL these emit has to be absolute and built from the configured
 * public base URL, and the sitemap has to reflect the per-page eligibility
 * rules rather than any hardcoded page list.
 */
class StaticSitemapTest extends TestCase
{
    use RefreshDatabase;

    private function baseUrl(): string
    {
        return rtrim((string) config('seo.public_base_url'), '/');
    }

    /**
     * A real webserver serves a static file under public/ before routing
     * ever runs, silently shadowing these dynamic routes. Laravel's HTTP
     * test client dispatches straight through the router and cannot catch
     * that, so it is asserted directly.
     */
    public function test_no_static_file_shadows_the_dynamic_sitemap_or_robots_routes(): void
    {
        $this->assertFileDoesNotExist(public_path('robots.txt'));
        $this->assertFileDoesNotExist(public_path('sitemap.xml'));
    }

    public function test_sitemap_is_served_as_xml(): void
    {
        $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/xml; charset=UTF-8');
    }

    public function test_sitemap_handles_having_no_eligible_pages(): void
    {
        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
        ]);

        $response = $this->get('/sitemap.xml')->assertOk();

        $this->assertStringNotContainsString('<loc>', $response->getContent());
    }

    public function test_sitemap_lists_only_eligible_pages(): void
    {
        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en', 'ar' => '/ar'],
        ]);

        Page::factory()->create([
            'key' => 'noindex-page',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/noindex-page'],
            'is_indexable' => false,
        ]);

        Page::factory()->create([
            'key' => 'excluded-page',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/excluded-page'],
            'include_in_sitemap' => false,
        ]);

        Page::factory()->draft()->create([
            'key' => 'draft-page',
            'public_path' => ['en' => '/en/draft-page'],
        ]);

        Page::factory()->archived()->create([
            'key' => 'archived-page',
            'public_path' => ['en' => '/en/archived-page'],
        ]);

        $body = $this->get('/sitemap.xml')->assertOk()->getContent();

        $this->assertStringContainsString('<loc>'.$this->baseUrl().'/en</loc>', $body);
        $this->assertStringNotContainsString('noindex-page', $body);
        $this->assertStringNotContainsString('excluded-page', $body);
        $this->assertStringNotContainsString('draft-page', $body);
        $this->assertStringNotContainsString('archived-page', $body);
    }

    public function test_soft_deleted_pages_are_absent_from_the_sitemap(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/about'],
        ]);

        $page->delete();

        $this->assertStringNotContainsString('about-us', $this->get('/sitemap.xml')->getContent());
    }

    /**
     * The site's own shape: one address per page, whatever language it is
     * read in, so the page is listed once and carries no hreflang at all.
     */
    public function test_sitemap_lists_a_page_once_with_no_hreflang(): void
    {
        config(['seo.localized_urls' => false]);
        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/about', 'fr' => '/fr/a-propos'],
        ]);

        $body = $this->get('/sitemap.xml')->getContent();

        $this->assertSame(1, substr_count($body, '<loc>'));
        $this->assertStringContainsString('<loc>'.$this->baseUrl().'/about</loc>', $body);
        $this->assertStringNotContainsString('/fr/a-propos', $body);
        $this->assertStringNotContainsString('hreflang', $body);
    }

    /**
     * The same page with localized URLs turned on. Kept covered so that
     * moving to locale-prefixed URLs is a configuration change rather than
     * untested new behaviour.
     */
    public function test_sitemap_emits_one_entry_per_locale_with_hreflang_alternates(): void
    {
        config(['seo.localized_urls' => true]);

        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en', 'ar' => '/ar'],
        ]);

        $body = $this->get('/sitemap.xml')->getContent();

        $en = $this->baseUrl().'/en';
        $ar = $this->baseUrl().'/ar';

        $this->assertStringContainsString("<loc>{$en}</loc>", $body);
        $this->assertStringNotContainsString("<loc>{$ar}</loc>", $body);
        $this->assertStringContainsString('hreflang="en" href="'.$en.'"', $body);
        $this->assertStringNotContainsString('hreflang="ar"', $body);
    }

    public function test_sitemap_omits_fallback_only_locales(): void
    {
        config(['seo.localized_urls' => true]);

        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/faq'],
        ]);

        $body = $this->get('/sitemap.xml')->getContent();

        $this->assertStringContainsString('<loc>'.$this->baseUrl().'/en/faq</loc>', $body);
        $this->assertStringNotContainsString('hreflang="ar"', $body);
    }

    public function test_sitemap_urls_are_absolute_and_never_contain_a_double_slash(): void
    {
        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            // Stored without a leading slash on purpose: the joined URL must
            // still be well-formed.
            'public_path' => ['en' => 'en/about'],
        ]);

        $body = $this->get('/sitemap.xml')->getContent();

        $this->assertStringContainsString('<loc>'.$this->baseUrl().'/en/about</loc>', $body);
        $this->assertStringNotContainsString($this->baseUrl().'//', $body);
    }

    public function test_sitemap_excludes_a_page_with_a_different_canonical_override(): void
    {
        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en', 'ar' => '/ar'],
            'canonical_url' => 'https://example.test/custom-canonical',
        ]);

        $body = $this->get('/sitemap.xml')->getContent();

        $this->assertStringNotContainsString('<loc>', $body);
        $this->assertStringNotContainsString('<loc>'.$this->baseUrl().'/en</loc>', $body);
    }

    // ── robots.txt ────────────────────────────────────────────────────────

    public function test_robots_txt_serves_the_permissive_default_without_any_stored_setting(): void
    {
        $response = $this->get('/robots.txt');

        $response->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8');

        $body = $response->getContent();

        $this->assertStringContainsString('User-agent: *', $body);
        $this->assertStringContainsString('Allow: /', $body);
        $this->assertStringNotContainsString('Disallow: /', $body);
    }

    public function test_robots_txt_appends_the_sitemap_directive_from_config(): void
    {
        $body = $this->get('/robots.txt')->getContent();

        $this->assertStringContainsString('Sitemap: '.$this->baseUrl().'/sitemap.xml', $body);
        $this->assertStringNotContainsString($this->baseUrl().'//sitemap.xml', $body);
    }

    public function test_robots_txt_serves_the_stored_body(): void
    {
        Setting::query()->create([
            'key' => SitemapController::ROBOTS_SETTING_KEY,
            'value' => "User-agent: *\nDisallow: /admin",
            'value_type' => SettingValueType::Text,
            'group' => 'seo',
            'is_public' => false,
        ]);

        $body = $this->get('/robots.txt')->getContent();

        $this->assertStringContainsString('Disallow: /admin', $body);
        $this->assertStringContainsString('Sitemap: '.$this->baseUrl().'/sitemap.xml', $body);
    }

    public function test_robots_txt_falls_back_to_the_default_when_the_stored_body_is_blank(): void
    {
        Setting::query()->create([
            'key' => SitemapController::ROBOTS_SETTING_KEY,
            'value' => '   ',
            'value_type' => SettingValueType::Text,
            'group' => 'seo',
            'is_public' => false,
        ]);

        $this->assertStringContainsString('Allow: /', $this->get('/robots.txt')->getContent());
    }

    /** SEO output is public by nature, but it must still leak nothing else. */
    public function test_crawler_files_expose_no_internal_data(): void
    {
        Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en'],
        ]);

        foreach ([$this->get('/robots.txt')->getContent(), $this->get('/sitemap.xml')->getContent()] as $body) {
            $this->assertStringNotContainsString((string) config('app.key'), $body);
            $this->assertStringNotContainsString(base_path(), $body);
            $this->assertStringNotContainsString('created_by_admin_id', $body);
        }
    }
}
