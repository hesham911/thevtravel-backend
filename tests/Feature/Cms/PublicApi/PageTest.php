<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PageTest extends TestCase
{
    use RefreshDatabase, \Tests\Feature\Cms\Concerns\ApprovesLegalFixtures;

    private function url(string $key): string
    {
        return "/api/public/pages/{$key}";
    }

    public function test_published_page_can_be_fetched_by_key(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('about-us'));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.key', 'about-us');
    }

    public function test_draft_page_returns_404(): void
    {
        Page::factory()->draft()->create(['key' => 'draft-page']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('draft-page'))->assertNotFound();
    }

    public function test_archived_page_returns_404(): void
    {
        Page::factory()->archived()->create(['key' => 'archived-page']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('archived-page'))->assertNotFound();
    }

    public function test_nonexistent_page_returns_404(): void
    {
        $this->approveLegalFixtures();
        $this->getJson($this->url('does-not-exist'))->assertNotFound();
    }

    public function test_privacy_policy_page_is_available(): void
    {
        Page::factory()->create(['key' => 'privacy-policy', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('privacy-policy'))->assertOk();
    }

    public function test_terms_and_conditions_page_is_available(): void
    {
        Page::factory()->create(['key' => 'terms-and-conditions', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('terms-and-conditions'))->assertOk();
    }

    public function test_page_returns_localized_title_and_content_from_section_data(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'content',
            'status' => ContentStatus::Published,
            'data' => [
                'title' => ['en' => 'About Us', 'fr' => 'من نحن'],
                'body' => ['en' => 'English content', 'fr' => 'المحتوى العربي'],
            ],
        ]);

        $this->approveLegalFixtures();
        $arResponse = $this->getJson($this->url('about-us').'?lang=fr');
        $this->approveLegalFixtures();
        $enResponse = $this->getJson($this->url('about-us').'?lang=en');

        $arResponse->assertJsonPath('data.title', 'من نحن')
            ->assertJsonPath('data.content', 'المحتوى العربي');

        $enResponse->assertJsonPath('data.title', 'About Us')
            ->assertJsonPath('data.content', 'English content');
    }

    public function test_page_response_includes_expected_fields(): void
    {
        Page::factory()->create(['key' => 'about-us', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonStructure([
                'data' => ['key', 'title', 'content', 'meta_title', 'meta_description', 'banner_url', 'published_at'],
            ])
            ->assertJsonMissingPath('data.slug');
    }

    public function test_response_exposes_key_and_never_slug(): void
    {
        Page::factory()->create(['key' => 'privacy-policy', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('privacy-policy'))
            ->assertOk()
            ->assertJsonPath('data.key', 'privacy-policy')
            ->assertJsonMissingPath('data.slug');
    }

    public function test_page_content_is_read_from_published_content_section(): void
    {
        $page = Page::factory()->create([
            'key' => 'privacy-policy',
            'status' => ContentStatus::Published,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'content',
            'status' => ContentStatus::Published,
            'data' => [
                'title' => ['en' => 'Section Title', 'fr' => 'عنوان القسم'],
                'body' => ['en' => 'Section Body', 'fr' => 'محتوى القسم'],
                'meta_title' => ['en' => 'Section Meta Title'],
                'meta_description' => ['en' => 'Section Meta Description'],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('privacy-policy'))->assertOk();

        $response->assertJsonPath('data.title', 'Section Title')
            ->assertJsonPath('data.content', 'Section Body')
            ->assertJsonPath('data.meta_title', 'Section Meta Title')
            ->assertJsonPath('data.meta_description', 'Section Meta Description');
    }

    /**
     * A section-driven page has no `content` section, so it has no page-level
     * body or section-sourced SEO — but it still has a page title, which is
     * its own label rather than anything lifted out of a section.
     */
    public function test_page_without_content_section_falls_back_to_its_label(): void
    {
        $page = Page::factory()->create([
            'key' => 'about-us',
            'label' => 'About Us',
            'status' => ContentStatus::Published,
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('about-us'))->assertOk();

        $response->assertJsonPath('data.title', 'About Us')
            ->assertJsonPath('data.content', null)
            ->assertJsonPath('data.meta_title', null)
            ->assertJsonPath('data.meta_description', null);

        $this->assertSame('About Us', $page->label);
    }

    public function test_page_content_ignores_draft_content_section(): void
    {
        $page = Page::factory()->create([
            'key' => 'privacy-policy',
            'label' => 'Privacy Policy',
            'status' => ContentStatus::Published,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'content',
            'status' => ContentStatus::Draft,
            'data' => ['title' => ['en' => 'Draft Section Title']],
        ]);

        // The draft section contributes nothing, so the page falls back to
        // its label — never to the unpublished section's title.
        $this->approveLegalFixtures();
        $this->getJson($this->url('privacy-policy'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Privacy Policy')
            ->assertJsonPath('data.content', null);
    }

    /**
     * The endpoint serves the page's published, definition-registered
     * sections inline. Regression guard: the controller eager-loads them,
     * but PageResource has to serialize the relation or they are silently
     * dropped from the response.
     */
    public function test_page_response_includes_published_registered_sections(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'featured_journeys',
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home'))->assertOk();

        $response->assertJsonPath('success', true)
            ->assertJsonPath('data.key', 'home')
            ->assertJsonStructure([
                'data' => [
                    'sections' => [
                        ['id', 'page_key', 'section_key', 'title', 'subtitle', 'body', 'data', 'sort_order', 'media'],
                    ],
                ],
            ])
            ->assertJsonCount(2, 'data.sections')
            ->assertJsonPath('data.sections.0.section_key', 'journeys_hero')
            ->assertJsonPath('data.sections.0.page_key', 'home')
            ->assertJsonPath('data.sections.1.section_key', 'featured_journeys');
    }

    public function test_page_sections_key_is_present_even_when_page_has_no_sections(): void
    {
        Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.sections', []);
    }

    public function test_page_sections_exclude_draft_and_archived_sections(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSection::factory()->draft()->create([
            'page_id' => $page->id,
            'section_key' => 'featured_journeys',
            'sort_order' => 2,
        ]);

        PageSection::factory()->archived()->create([
            'page_id' => $page->id,
            'section_key' => 'transfer_banner',
            'sort_order' => 3,
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home'))->assertOk();

        $sectionKeys = array_column($response->json('data.sections'), 'section_key');

        $this->assertSame(['journeys_hero'], $sectionKeys);
    }

    /** The controller filters to the keys the ContentDefinitionRegistry declares for the page. */
    public function test_page_sections_exclude_section_keys_not_defined_in_the_registry(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'not-a-registered-section',
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home'))->assertOk();

        $sectionKeys = array_column($response->json('data.sections'), 'section_key');

        $this->assertSame(['journeys_hero'], $sectionKeys);
    }

    /**
     * Every field the `hero` content definition declares must survive
     * serialization: the common ones are lifted to the top level, the
     * section-specific ones stay inside `data`. Nothing may vanish.
     */
    public function test_hero_section_exposes_every_defined_field(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
            'data' => [
                'title' => ['en' => 'Hero Title', 'fr' => 'عنوان'],
                'subtitle' => ['en' => 'Hero Subtitle', 'fr' => 'وصف'],
                'primary_cta_text' => ['en' => 'Primary', 'fr' => 'أساسي'],
                'secondary_cta_text' => ['en' => 'Secondary', 'fr' => 'ثانوي'],
                'stat_clients_text' => ['en' => '100+ Clients', 'fr' => '+100 عميل'],
                'stat_projects_text' => ['en' => '50+ Projects', 'fr' => '+50 مشروع'],
            ],
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.sections.0.title', 'Hero Title')
            ->assertJsonPath('data.sections.0.subtitle', 'Hero Subtitle')
            ->assertJsonPath('data.sections.0.data.primary_cta_text', 'Primary')
            ->assertJsonPath('data.sections.0.data.secondary_cta_text', 'Secondary')
            ->assertJsonPath('data.sections.0.data.stat_clients_text', '100+ Clients')
            ->assertJsonPath('data.sections.0.data.stat_projects_text', '50+ Projects');

        $this->approveLegalFixtures();
        $this->getJson($this->url('home').'?lang=fr')
            ->assertOk()
            ->assertJsonPath('data.sections.0.title', 'عنوان')
            ->assertJsonPath('data.sections.0.subtitle', 'وصف')
            ->assertJsonPath('data.sections.0.data.primary_cta_text', 'أساسي')
            ->assertJsonPath('data.sections.0.data.secondary_cta_text', 'ثانوي')
            ->assertJsonPath('data.sections.0.data.stat_clients_text', '+100 عميل')
            ->assertJsonPath('data.sections.0.data.stat_projects_text', '+50 مشروع');
    }

    /**
     * A section whose real content lives in page_section_items (a schema
     * unlike hero's) must expose those rows. Regression guard: the resource
     * previously serialized only the `data` blob, silently dropping every
     * item row.
     */
    public function test_section_items_are_serialized_and_localized(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'why_travel',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
            'data' => ['title' => ['en' => 'Our Working Process', 'fr' => 'آلية العمل']],
        ]);

        PageSectionItem::factory()->forSection($section)->create([
            'title' => ['en' => 'Discovery', 'fr' => 'الاكتشاف'],
            'description' => ['en' => 'Understanding your vision', 'fr' => 'فهم رؤيتك'],
            'icon' => 'discovery',
            'link' => 'https://example.test/discovery',
            'sort_order' => 1,
            'status' => ContentStatus::Published,
        ]);

        PageSectionItem::factory()->forSection($section)->create([
            'title' => ['en' => 'Delivery', 'fr' => 'التسليم'],
            'sort_order' => 2,
            'status' => ContentStatus::Published,
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home'))->assertOk();

        $response->assertJsonStructure([
            'data' => [
                'sections' => [
                    ['items' => [['id', 'title', 'description', 'icon', 'link', 'image_url']]],
                ],
            ],
        ])
            ->assertJsonCount(2, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'Discovery')
            ->assertJsonPath('data.sections.0.items.0.description', 'Understanding your vision')
            ->assertJsonPath('data.sections.0.items.0.icon', 'discovery')
            ->assertJsonPath('data.sections.0.items.0.link', 'https://example.test/discovery')
            ->assertJsonPath('data.sections.0.items.0.image_url', null)
            ->assertJsonPath('data.sections.0.items.1.title', 'Delivery');

        $this->approveLegalFixtures();
        $this->getJson($this->url('home').'?lang=fr')
            ->assertOk()
            ->assertJsonPath('data.sections.0.items.0.title', 'الاكتشاف')
            ->assertJsonPath('data.sections.0.items.0.description', 'فهم رؤيتك');
    }

    public function test_section_items_exclude_draft_items(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'featured_journeys',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSectionItem::factory()->forSection($section)->create([
            'title' => ['en' => 'Published Partner'],
            'sort_order' => 1,
            'status' => ContentStatus::Published,
        ]);

        PageSectionItem::factory()->forSection($section)->draft()->create([
            'title' => ['en' => 'Draft Partner'],
            'sort_order' => 2,
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonCount(1, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'Published Partner');
    }

    public function test_items_key_is_always_present_even_for_sections_without_items(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.sections.0.items', []);
    }

    // ── Page-level SEO columns ────────────────────────────────────────────

    public function test_page_returns_stored_seo_columns_in_both_locales(): void
    {
        Page::factory()->create([
            'key' => 'home',
            'label' => 'Home',
            'status' => ContentStatus::Published,
            'meta_title' => ['en' => 'Example Site — Home', 'fr' => 'موقع مثال — الرئيسية'],
            'meta_description' => ['en' => 'Digital impact.', 'fr' => 'تأثير رقمي.'],
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.meta_title', 'Example Site — Home')
            ->assertJsonPath('data.meta_description', 'Digital impact.');

        $this->approveLegalFixtures();
        $this->getJson($this->url('home').'?lang=fr')
            ->assertOk()
            ->assertJsonPath('data.meta_title', 'موقع مثال — الرئيسية')
            ->assertJsonPath('data.meta_description', 'تأثير رقمي.');
    }

    public function test_page_seo_columns_take_precedence_over_the_content_section(): void
    {
        $page = Page::factory()->create([
            'key' => 'privacy-policy',
            'label' => 'Privacy Policy',
            'status' => ContentStatus::Published,
            'meta_title' => ['en' => 'Column Meta Title'],
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'content',
            'status' => ContentStatus::Published,
            'data' => [
                'meta_title' => ['en' => 'Section Meta Title'],
                'meta_description' => ['en' => 'Section Meta Description'],
            ],
        ]);

        // The column wins where it has a value; the section still fills the
        // gap for the field the column leaves empty.
        $this->approveLegalFixtures();
        $this->getJson($this->url('privacy-policy'))
            ->assertOk()
            ->assertJsonPath('data.meta_title', 'Column Meta Title')
            ->assertJsonPath('data.meta_description', 'Section Meta Description');
    }

    // ── published_at lifecycle ────────────────────────────────────────────

    public function test_published_at_is_returned_as_an_iso8601_timestamp(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.published_at', $page->fresh()->published_at->toIso8601String());
    }

    public function test_publishing_a_draft_page_stamps_published_at(): void
    {
        $page = Page::factory()->draft()->create(['key' => 'home']);

        $this->assertNull($page->published_at);

        $page->update(['status' => ContentStatus::Published]);

        $this->assertNotNull($page->fresh()->published_at);
    }

    public function test_editing_an_already_published_page_does_not_reset_published_at(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
        ]);

        $originalPublishedAt = $page->fresh()->published_at;

        $this->travel(1)->days();
        $page->update(['label' => 'Renamed Home']);

        $this->assertTrue($originalPublishedAt->equalTo($page->fresh()->published_at));
    }

    public function test_unpublishing_and_republishing_preserves_the_original_published_at(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'status' => ContentStatus::Published,
        ]);

        $originalPublishedAt = $page->fresh()->published_at;

        $this->travel(1)->days();
        $page->update(['status' => ContentStatus::Draft]);

        // Unpublishing must not fabricate or clear a publication date.
        $this->assertTrue($originalPublishedAt->equalTo($page->fresh()->published_at));

        $this->travel(1)->days();
        $page->update(['status' => ContentStatus::Published]);

        $this->assertTrue($originalPublishedAt->equalTo($page->fresh()->published_at));
    }

    // ── SEO contract (canonical_url / robots / alternates) ────────────────

    public function test_page_response_exposes_the_seo_keys(): void
    {
        Page::factory()->create(['key' => 'about-us', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'key', 'title', 'content', 'meta_title', 'meta_description',
                    'canonical_url', 'robots' => ['index', 'follow'], 'alternates',
                    'banner_url', 'published_at', 'sections',
                ],
            ]);
    }

    public function test_canonical_url_is_null_until_the_page_has_a_public_path(): void
    {
        Page::factory()->create(['key' => 'about-us', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.canonical_url', null)
            ->assertJsonPath('data.alternates', []);
    }

    public function test_fallback_only_locale_uses_the_english_canonical(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/about', 'fr' => '/ar/about'],
        ]);

        $base = rtrim((string) config('seo.public_base_url'), '/');

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.canonical_url', $base.'/en/about');

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us').'?lang=fr')
            ->assertOk()
            ->assertJsonPath('data.canonical_url', $base.'/en/about')
            ->assertJsonPath('data.robots.index', false);
    }

    public function test_an_explicit_canonical_url_wins_over_the_public_path(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/about'],
            'canonical_url' => 'https://example.test/canonical',
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.canonical_url', 'https://example.test/canonical');
    }

    public function test_alternates_omit_fallback_only_locales_even_with_stored_paths(): void
    {
        // Per-language public paths, which the site does not use: it serves
        // one URL per page (config `seo.localized_urls`). The capability stays
        // covered so moving to locale-prefixed URLs is a configuration change
        // against tested behaviour.
        config(['seo.localized_urls' => true]);

        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/about', 'fr' => '/ar/about'],
        ]);

        $base = rtrim((string) config('seo.public_base_url'), '/');

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.alternates', [
                ['hreflang' => 'en', 'url' => $base.'/en/about'],
            ]);
    }

    public function test_robots_reports_index_for_an_indexable_page(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'is_indexable' => true,
            'public_path' => ['en' => '/about'],
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.robots.index', true)
            ->assertJsonPath('data.robots.follow', true);
    }

    public function test_robots_reports_noindex_for_a_page_marked_not_indexable(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'is_indexable' => false,
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.robots.index', false);
    }

    /**
     * Phase 5 is additive: every key the response carried before must still
     * be present, under the same name.
     */
    public function test_no_previously_published_key_was_removed_or_renamed(): void
    {
        Page::factory()->create(['key' => 'about-us', 'status' => ContentStatus::Published]);

        $this->approveLegalFixtures();
        $data = $this->getJson($this->url('about-us'))->assertOk()->json('data');

        foreach (['key', 'title', 'content', 'meta_title', 'meta_description', 'banner_url', 'published_at', 'sections'] as $key) {
            $this->assertArrayHasKey($key, $data);
        }

        $this->assertArrayNotHasKey('slug', $data);
    }

    /** Guards the already-fixed sections/items behaviour against this change. */
    public function test_page_metadata_change_does_not_regress_sections_and_items(): void
    {
        $page = Page::factory()->create([
            'key' => 'home',
            'label' => 'Home',
            'status' => ContentStatus::Published,
            'meta_title' => ['en' => 'Example Site — Home'],
        ]);

        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'featured_journeys',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSectionItem::factory()->forSection($section)->create([
            'title' => ['en' => 'A Partner'],
            'status' => ContentStatus::Published,
        ]);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Home')
            ->assertJsonPath('data.meta_title', 'Example Site — Home')
            ->assertJsonCount(1, 'data.sections')
            ->assertJsonPath('data.sections.0.section_key', 'featured_journeys')
            ->assertJsonCount(1, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'A Partner');
    }
}
