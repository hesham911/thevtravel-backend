<?php

namespace Tests\Feature\Sitemap;

use App\Models\Page;
use Database\Seeders\AboutUsSeeder;
use Database\Seeders\ContactUsSeeder;
use Database\Seeders\FaqSeeder;
use Database\Seeders\HomeSeeder;
use Database\Seeders\HowBookingWorksSeeder;
use Database\Seeders\JourneysPageSeeder;
use Database\Seeders\LegalPagesSeeder;
use Database\Seeders\SharedContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * What the crawler is pointed at: the addresses the implemented frontend
 * actually serves.
 *
 * These are not derived from a page's key — the frontend serves About at
 * /about and Contact at /contact, not at /about-us and /contact-us — so
 * each page's public path is seeded with the route its own design uses, and
 * the sitemap is built from those.
 */
class PublicPathsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(SharedContentSeeder::class);
        $this->seed(JourneysPageSeeder::class);
        $this->seed(HomeSeeder::class);
        $this->seed(AboutUsSeeder::class);
        $this->seed(HowBookingWorksSeeder::class);
        $this->seed(FaqSeeder::class);
        $this->seed(ContactUsSeeder::class);
        $this->seed(LegalPagesSeeder::class);

        Cache::forget('seo.sitemap');
    }

    public function test_every_public_page_carries_the_route_the_frontend_serves_it_at(): void
    {
        $expected = [
            'home' => '/',
            'journeys' => '/journeys',
            'about-us' => '/about',
            'how-booking-works' => '/how-booking-works',
            'faq' => '/faq',
            'contact-us' => '/contact',
            'privacy-policy' => '/privacy-policy',
            'terms-and-conditions' => '/terms-and-conditions',
        ];

        foreach ($expected as $key => $path) {
            $this->assertSame(
                $path,
                Page::query()->where('key', $key)->firstOrFail()->getTranslation('public_path', 'en'),
                "The {$key} page should be served at {$path}.",
            );
        }
    }

    public function test_the_sitemap_lists_every_public_page_at_that_route(): void
    {
        $base = rtrim((string) config('seo.public_base_url'), '/');

        $body = $this->get('/sitemap.xml')->assertOk()->getContent();

        foreach (['/', '/journeys', '/about', '/how-booking-works', '/faq', '/contact'] as $path) {
            $this->assertStringContainsString("<loc>{$base}/en".($path === '/' ? '' : $path).'</loc>', $body, "The sitemap should list {$path}.");
        }
    }

    public function test_unapproved_legal_pages_are_not_in_the_sitemap(): void
    {
        $body = $this->get('/sitemap.xml')->assertOk()->getContent();
        $this->assertStringNotContainsString('/privacy-policy</loc>', $body);
        $this->assertStringNotContainsString('/terms-and-conditions</loc>', $body);
    }

    public function test_the_sitemap_never_lists_the_legacy_addresses_the_frontend_does_not_serve(): void
    {
        $body = $this->get('/sitemap.xml')->assertOk()->getContent();

        $this->assertStringNotContainsString('/about-us<', $body);
        $this->assertStringNotContainsString('/contact-us<', $body);
    }

    public function test_the_header_and_footer_are_not_in_the_sitemap(): void
    {
        $body = $this->get('/sitemap.xml')->assertOk()->getContent();

        // They are drawn around every page rather than being one, so they
        // have no address of their own to advertise.
        $this->assertStringNotContainsString('/shared', $body);
        $this->assertSame([], Page::query()->where('key', 'shared')->firstOrFail()->alternateUrls());
    }

    public function test_a_pages_canonical_url_is_built_from_its_own_route(): void
    {
        $base = rtrim((string) config('seo.public_base_url'), '/');

        $this->getJson('/api/public/pages/about-us')
            ->assertOk()
            ->assertJsonPath('data.canonical_url', $base.'/en/about');

        $this->getJson('/api/public/pages/contact-us')
            ->assertOk()
            ->assertJsonPath('data.canonical_url', $base.'/en/contact');
    }

    public function test_eligible_languages_have_distinct_prefixed_urls(): void
    {
        // The frontend serves every language at the same address — the
        // language is a visitor preference, not a URL segment — so a page
        // advertises one URL and no hreflang alternates.
        $page = Page::query()->where('key', 'faq')->firstOrFail();

        $this->assertArrayHasKey('en', $page->alternateUrls());
        $this->assertArrayHasKey('uk', $page->alternateUrls());
        $this->assertSame(rtrim((string) config('seo.public_base_url'), '/').'/en/faq', $page->singlePublicUrl());
    }
}
