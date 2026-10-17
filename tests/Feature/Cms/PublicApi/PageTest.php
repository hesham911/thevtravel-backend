<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PageTest extends TestCase
{
    use RefreshDatabase;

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

        $response = $this->getJson($this->url('about-us'));

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.key', 'about-us');
    }

    public function test_draft_page_returns_404(): void
    {
        Page::factory()->draft()->create(['key' => 'draft-page']);

        $this->getJson($this->url('draft-page'))->assertNotFound();
    }

    public function test_archived_page_returns_404(): void
    {
        Page::factory()->archived()->create(['key' => 'archived-page']);

        $this->getJson($this->url('archived-page'))->assertNotFound();
    }

    public function test_nonexistent_page_returns_404(): void
    {
        $this->getJson($this->url('does-not-exist'))->assertNotFound();
    }

    public function test_privacy_policy_page_is_available(): void
    {
        Page::factory()->create(['key' => 'privacy-policy', 'status' => ContentStatus::Published]);

        $this->getJson($this->url('privacy-policy'))->assertOk();
    }

    public function test_terms_and_conditions_page_is_available(): void
    {
        Page::factory()->create(['key' => 'terms-and-conditions', 'status' => ContentStatus::Published]);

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
                'title' => ['en' => 'About Us', 'ar' => 'من نحن'],
                'body' => ['en' => 'English content', 'ar' => 'المحتوى العربي'],
            ],
        ]);

        $arResponse = $this->getJson($this->url('about-us').'?lang=ar');
        $enResponse = $this->getJson($this->url('about-us').'?lang=en');

        $arResponse->assertJsonPath('data.title', 'من نحن')
            ->assertJsonPath('data.content', 'المحتوى العربي');

        $enResponse->assertJsonPath('data.title', 'About Us')
            ->assertJsonPath('data.content', 'English content');
    }

    public function test_page_response_includes_expected_fields(): void
    {
        Page::factory()->create(['key' => 'about-us', 'status' => ContentStatus::Published]);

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
                'title' => ['en' => 'Section Title', 'ar' => 'عنوان القسم'],
                'body' => ['en' => 'Section Body', 'ar' => 'محتوى القسم'],
                'meta_title' => ['en' => 'Section Meta Title'],
                'meta_description' => ['en' => 'Section Meta Description'],
            ],
        ]);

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
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'our_services',
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);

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
            ->assertJsonPath('data.sections.0.section_key', 'hero')
            ->assertJsonPath('data.sections.0.page_key', 'home')
            ->assertJsonPath('data.sections.1.section_key', 'our_services');
    }

    public function test_page_sections_key_is_present_even_when_page_has_no_sections(): void
    {
        Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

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
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSection::factory()->draft()->create([
            'page_id' => $page->id,
            'section_key' => 'our_services',
            'sort_order' => 2,
        ]);

        PageSection::factory()->archived()->create([
            'page_id' => $page->id,
            'section_key' => 'partners',
            'sort_order' => 3,
        ]);

        $response = $this->getJson($this->url('home'))->assertOk();

        $sectionKeys = array_column($response->json('data.sections'), 'section_key');

        $this->assertSame(['hero'], $sectionKeys);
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
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'not-a-registered-section',
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);

        $response = $this->getJson($this->url('home'))->assertOk();

        $sectionKeys = array_column($response->json('data.sections'), 'section_key');

        $this->assertSame(['hero'], $sectionKeys);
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
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
            'data' => [
                'title' => ['en' => 'Hero Title', 'ar' => 'عنوان'],
                'subtitle' => ['en' => 'Hero Subtitle', 'ar' => 'وصف'],
                'primary_cta_text' => ['en' => 'Primary', 'ar' => 'أساسي'],
                'secondary_cta_text' => ['en' => 'Secondary', 'ar' => 'ثانوي'],
                'stat_clients_text' => ['en' => '100+ Clients', 'ar' => '+100 عميل'],
                'stat_projects_text' => ['en' => '50+ Projects', 'ar' => '+50 مشروع'],
            ],
        ]);

        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.sections.0.title', 'Hero Title')
            ->assertJsonPath('data.sections.0.subtitle', 'Hero Subtitle')
            ->assertJsonPath('data.sections.0.data.primary_cta_text', 'Primary')
            ->assertJsonPath('data.sections.0.data.secondary_cta_text', 'Secondary')
            ->assertJsonPath('data.sections.0.data.stat_clients_text', '100+ Clients')
            ->assertJsonPath('data.sections.0.data.stat_projects_text', '50+ Projects');

        $this->getJson($this->url('home').'?lang=ar')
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
            'section_key' => 'working_process',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
            'data' => ['title' => ['en' => 'Our Working Process', 'ar' => 'آلية العمل']],
        ]);

        PageSectionItem::factory()->forSection($section)->create([
            'title' => ['en' => 'Discovery', 'ar' => 'الاكتشاف'],
            'description' => ['en' => 'Understanding your vision', 'ar' => 'فهم رؤيتك'],
            'icon' => 'discovery',
            'link' => 'https://example.test/discovery',
            'sort_order' => 1,
            'status' => ContentStatus::Published,
        ]);

        PageSectionItem::factory()->forSection($section)->create([
            'title' => ['en' => 'Delivery', 'ar' => 'التسليم'],
            'sort_order' => 2,
            'status' => ContentStatus::Published,
        ]);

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

        $this->getJson($this->url('home').'?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.sections.0.items.0.title', 'الاكتشاف')
            ->assertJsonPath('data.sections.0.items.0.description', 'فهم رؤيتك');
    }

    public function test_section_items_exclude_draft_items(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'partners',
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
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.sections.0.items', []);
    }

    // ── Home hero: items are the Service Category slider ──────────────────

    private function publishedHomeHero(array $data = []): PageSection
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        return PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
            'data' => $data,
        ]);
    }

    public function test_home_hero_returns_subtitle_title_body_and_category_slider_items(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $this->publishedHomeHero([
            'subtitle' => ['en' => 'Where', 'ar' => 'حيث'],
            'title' => ['en' => 'Ideas Become Digital Impact', 'ar' => 'تتحول الأفكار إلى تأثير رقمي'],
            'body' => ['en' => 'English description', 'ar' => 'وصف عربي'],
            'primary_cta_text' => ['en' => "Let's Build", 'ar' => 'لنبدأ البناء'],
        ]);

        $category = ServiceCategory::factory()->create([
            'key' => 'technology-solutions',
            'name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
            'sort_order' => 1,
        ]);
        $category->addMedia(UploadedFile::fake()->image('tech.png'))->toMediaCollection('image');

        $hero = $this->getJson($this->url('home'))->assertOk()->json('data.sections.0');

        $this->assertSame('hero', $hero['section_key']);
        $this->assertSame('Where', $hero['subtitle']);
        $this->assertSame('Ideas Become Digital Impact', $hero['title']);
        $this->assertSame('English description', $hero['body']);
        $this->assertSame("Let's Build", $hero['data']['primary_cta_text']);
        $this->assertArrayNotHasKey('title_prefix', $hero['data']);

        $this->assertCount(1, $hero['items']);
        $this->assertSame(['id', 'title', 'image_url', 'images', 'route'], array_keys($hero['items'][0]));
        $this->assertSame($category->id, $hero['items'][0]['id']);
        $this->assertSame('Technology Solutions', $hero['items'][0]['title']);
        $this->assertSame('/services/technology-solutions', $hero['items'][0]['route']);
        $this->assertStringStartsWith('http', $hero['items'][0]['image_url']);
        $this->assertStringContainsString('tech.png', $hero['items'][0]['image_url']);
        // Legacy image → hero slide only; the vector stays null until an
        // admin uploads one.
        $this->assertSame(['hero_image', 'vector'], array_keys($hero['items'][0]['images']));
        $this->assertSame($hero['items'][0]['image_url'], $hero['items'][0]['images']['hero_image']);
        $this->assertNull($hero['items'][0]['images']['vector']);

        $this->getJson($this->url('home').'?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.sections.0.subtitle', 'حيث')
            ->assertJsonPath('data.sections.0.title', 'تتحول الأفكار إلى تأثير رقمي')
            ->assertJsonPath('data.sections.0.body', 'وصف عربي')
            ->assertJsonPath('data.sections.0.items.0.title', 'الحلول التقنية');
    }

    public function test_home_hero_items_follow_category_publishing_and_sort_order_without_section_item_rows(): void
    {
        $hero = $this->publishedHomeHero();

        ServiceCategory::factory()->create(['name' => ['en' => 'Second', 'ar' => 'الثاني'], 'sort_order' => 2]);
        $first = ServiceCategory::factory()->create(['name' => ['en' => 'First', 'ar' => 'الأول'], 'sort_order' => 1]);
        ServiceCategory::factory()->draft()->create(['name' => ['en' => 'Hidden', 'ar' => 'مخفي']]);

        $this->assertSame(0, PageSectionItem::query()->where('page_section_id', $hero->id)->count());

        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonCount(2, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'First')
            ->assertJsonPath('data.sections.0.items.1.title', 'Second');

        // A category edited in its own dashboard is reflected with no extra record.
        $first->update(['name' => ['en' => 'Renamed', 'ar' => 'معاد التسمية']]);
        $this->getJson($this->url('home'))->assertJsonPath('data.sections.0.items.0.title', 'Renamed');

        $first->update(['status' => ContentStatus::Draft]);
        $this->getJson($this->url('home'))
            ->assertJsonCount(1, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'Second');
    }

    public function test_home_hero_ignores_page_section_item_rows_while_other_sections_still_use_them(): void
    {
        $hero = $this->publishedHomeHero();
        $page = $hero->page;

        $partners = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'partners',
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);

        PageSectionItem::factory()->forSection($hero)->create(['title' => ['en' => 'Stray Hero Row', 'ar' => 'صف']]);
        PageSectionItem::factory()->forSection($partners)->create(['title' => ['en' => 'Kanun Network', 'ar' => 'كانون']]);
        ServiceCategory::factory()->create(['name' => ['en' => 'Digital Marketing', 'ar' => 'التسويق الرقمي']]);

        $sections = $this->getJson($this->url('home'))->assertOk()->json('data.sections');

        $this->assertSame('hero', $sections[0]['section_key']);
        $this->assertSame(['Digital Marketing'], array_column($sections[0]['items'], 'title'));

        $this->assertSame('partners', $sections[1]['section_key']);
        $this->assertSame(['Kanun Network'], array_column($sections[1]['items'], 'title'));
    }

    public function test_home_hero_items_match_between_the_page_and_sections_endpoints_and_the_landing_slider(): void
    {
        $this->publishedHomeHero();
        ServiceCategory::factory()->create(['name' => ['en' => 'B', 'ar' => 'ب'], 'sort_order' => 2]);
        ServiceCategory::factory()->create(['name' => ['en' => 'A', 'ar' => 'أ'], 'sort_order' => 1]);
        ServiceCategory::factory()->draft()->create();

        $fromPage = $this->getJson($this->url('home'))->assertOk()->json('data.sections.0.items');
        $fromSections = $this->getJson('/api/public/pages/home/sections')->assertOk()->json('data.sections.0.items');
        $fromLanding = $this->getJson('/api/home')->assertOk()->json('data.hero_slider');

        $this->assertSame(['A', 'B'], array_column($fromPage, 'title'));
        $this->assertSame($fromPage, $fromSections);
        $this->assertSame($fromPage, $fromLanding);
    }

    // ── Home "Our Services": items are the Service Category cards ─────────

    private function publishedHomeOurServices(array $data = []): PageSection
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);

        return PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'our_services',
            'status' => ContentStatus::Published,
            'sort_order' => 2,
            'data' => $data,
        ]);
    }

    public function test_home_our_services_returns_cms_heading_and_category_cards_with_nested_services(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $this->publishedHomeOurServices([
            'title' => ['en' => 'Our Services', 'ar' => 'خدماتنا'],
            'subtitle' => ['en' => 'English description', 'ar' => 'وصف عربي'],
        ]);

        $category = ServiceCategory::factory()->create([
            'key' => 'technology-solutions',
            'name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
            'sort_order' => 1,
        ]);
        $category->addMedia(UploadedFile::fake()->image('tech.png'))->toMediaCollection('image');

        $web = Service::factory()->create([
            'service_category_id' => $category->id,
            'title' => ['en' => 'Web & Mobile Development', 'ar' => 'تطوير الويب والموبايل'],
            'sort_order' => 1,
        ]);
        $ai = Service::factory()->create([
            'service_category_id' => $category->id,
            'title' => ['en' => 'AI Solutions', 'ar' => 'حلول الذكاء الاصطناعي'],
            'sort_order' => 2,
        ]);

        $section = $this->getJson($this->url('home'))->assertOk()->json('data.sections.0');

        // Heading/description stay CMS-managed (title + subtitle only).
        $this->assertSame('our_services', $section['section_key']);
        $this->assertSame('Our Services', $section['title']);
        $this->assertSame('English description', $section['subtitle']);
        $this->assertNull($section['body']);

        // One card per category, in the exact shape the design needs.
        $this->assertCount(1, $section['items']);
        $card = $section['items'][0];
        $this->assertSame(['id', 'key', 'title', 'image_url', 'images', 'route', 'services'], array_keys($card));
        $this->assertSame($category->id, $card['id']);
        $this->assertSame('Technology Solutions', $card['title']);
        $this->assertSame('/services/technology-solutions', $card['route']);
        $this->assertStringStartsWith('http', $card['image_url']);
        $this->assertStringContainsString('tech.png', $card['image_url']);
        // The card's visual is the vector: a legacy-only category has none.
        $this->assertSame(['hero_image', 'vector'], array_keys($card['images']));
        $this->assertNull($card['images']['vector']);
        $this->assertStringContainsString('tech.png', $card['images']['hero_image']);

        // The list inside the card is the category's Service records — names only.
        $this->assertSame([
            ['id' => $web->id, 'title' => 'Web & Mobile Development'],
            ['id' => $ai->id, 'title' => 'AI Solutions'],
        ], $card['services']);

        $this->getJson($this->url('home').'?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.sections.0.title', 'خدماتنا')
            ->assertJsonPath('data.sections.0.subtitle', 'وصف عربي')
            ->assertJsonPath('data.sections.0.items.0.title', 'الحلول التقنية')
            ->assertJsonPath('data.sections.0.items.0.services.0.title', 'تطوير الويب والموبايل');
    }

    public function test_home_our_services_cards_follow_category_publishing_ordering_and_soft_deletes(): void
    {
        $section = $this->publishedHomeOurServices();

        ServiceCategory::factory()->create(['name' => ['en' => 'Second', 'ar' => 'الثاني'], 'sort_order' => 2]);
        $first = ServiceCategory::factory()->create(['name' => ['en' => 'First', 'ar' => 'الأول'], 'sort_order' => 1]);
        ServiceCategory::factory()->draft()->create(['name' => ['en' => 'Hidden', 'ar' => 'مخفي']]);
        $trashed = ServiceCategory::factory()->create(['name' => ['en' => 'Trashed', 'ar' => 'محذوف'], 'sort_order' => 0]);
        $trashed->delete();

        // No page_section_items are involved at all.
        $this->assertSame(0, PageSectionItem::query()->where('page_section_id', $section->id)->count());

        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonCount(2, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'First')
            ->assertJsonPath('data.sections.0.items.1.title', 'Second');

        // A newly published category appears with no edit to the Home section.
        ServiceCategory::factory()->create(['name' => ['en' => 'Third', 'ar' => 'الثالث'], 'sort_order' => 3]);
        $this->getJson($this->url('home'))
            ->assertJsonCount(3, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.2.title', 'Third');

        // …and an unpublished one disappears the same way.
        $first->update(['status' => ContentStatus::Draft]);
        $this->getJson($this->url('home'))
            ->assertJsonCount(2, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'Second');
    }

    public function test_home_our_services_card_lists_only_published_services_of_that_category_in_sort_order(): void
    {
        $this->publishedHomeOurServices();

        $tech = ServiceCategory::factory()->create(['name' => ['en' => 'Technology', 'ar' => 'تقنية'], 'sort_order' => 1]);
        $marketing = ServiceCategory::factory()->create(['name' => ['en' => 'Marketing', 'ar' => 'تسويق'], 'sort_order' => 2]);

        Service::factory()->create(['service_category_id' => $tech->id, 'title' => ['en' => 'B', 'ar' => 'ب'], 'sort_order' => 2]);
        Service::factory()->create(['service_category_id' => $tech->id, 'title' => ['en' => 'A', 'ar' => 'أ'], 'sort_order' => 1]);
        Service::factory()->draft()->create(['service_category_id' => $tech->id, 'title' => ['en' => 'Draft', 'ar' => 'مسودة']]);
        $trashed = Service::factory()->create(['service_category_id' => $tech->id, 'title' => ['en' => 'Trashed', 'ar' => 'محذوف'], 'sort_order' => 0]);
        $trashed->delete();
        Service::factory()->create(['service_category_id' => $marketing->id, 'title' => ['en' => 'Media Buying', 'ar' => 'شراء الوسائط']]);

        $items = $this->getJson($this->url('home'))->assertOk()->json('data.sections.0.items');

        $this->assertSame(['A', 'B'], array_column($items[0]['services'], 'title'));
        $this->assertSame(['Media Buying'], array_column($items[1]['services'], 'title'));

        // A newly published service lands inside its own category's card automatically.
        Service::factory()->create(['service_category_id' => $tech->id, 'title' => ['en' => 'C', 'ar' => 'ج'], 'sort_order' => 3]);
        $items = $this->getJson($this->url('home'))->json('data.sections.0.items');
        $this->assertSame(['A', 'B', 'C'], array_column($items[0]['services'], 'title'));

        // A category with no published services is still a card, with an empty list.
        $empty = ServiceCategory::factory()->create(['name' => ['en' => 'Empty', 'ar' => 'فارغ'], 'sort_order' => 3]);
        Service::factory()->draft()->create(['service_category_id' => $empty->id]);
        $items = $this->getJson($this->url('home'))->json('data.sections.0.items');
        $this->assertSame([], $items[2]['services']);
    }

    public function test_home_our_services_ignores_stray_page_section_item_rows(): void
    {
        $section = $this->publishedHomeOurServices();

        PageSectionItem::factory()->forSection($section)->create(['title' => ['en' => 'Stray CMS Card', 'ar' => 'صف']]);
        ServiceCategory::factory()->create(['name' => ['en' => 'Digital Marketing', 'ar' => 'التسويق الرقمي']]);

        $items = $this->getJson($this->url('home'))->assertOk()->json('data.sections.0.items');

        $this->assertSame(['Digital Marketing'], array_column($items, 'title'));
    }

    public function test_home_our_services_and_hero_are_both_views_over_the_same_categories(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'hero', 'status' => ContentStatus::Published, 'sort_order' => 1]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'our_services', 'status' => ContentStatus::Published, 'sort_order' => 2]);

        ServiceCategory::factory()->create(['name' => ['en' => 'B', 'ar' => 'ب'], 'sort_order' => 2]);
        ServiceCategory::factory()->create(['name' => ['en' => 'A', 'ar' => 'أ'], 'sort_order' => 1]);
        ServiceCategory::factory()->draft()->create();

        $sections = $this->getJson($this->url('home'))->assertOk()->json('data.sections');
        $fromSections = $this->getJson('/api/public/pages/home/sections')->assertOk()->json('data.sections');

        // Hero keeps its slide shape untouched; Our Services adds the nested list.
        $this->assertSame(['id', 'title', 'image_url', 'images', 'route'], array_keys($sections[0]['items'][0]));
        $this->assertSame(['id', 'key', 'title', 'image_url', 'images', 'route', 'services'], array_keys($sections[1]['items'][0]));
        $this->assertSame(['A', 'B'], array_column($sections[0]['items'], 'title'));
        $this->assertSame(['A', 'B'], array_column($sections[1]['items'], 'title'));
        $this->assertSame(array_column($sections[0]['items'], 'id'), array_column($sections[1]['items'], 'id'));

        // Both public page endpoints agree.
        $this->assertSame($sections[1]['items'], $fromSections[1]['items']);
    }

    public function test_home_our_services_does_not_query_per_category_or_per_service(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $this->publishedHomeOurServices();

        $ids = [];
        foreach (range(1, 6) as $i) {
            $category = ServiceCategory::factory()->create(['sort_order' => $i]);
            $category->addMedia(UploadedFile::fake()->image("c{$i}.png"))->toMediaCollection('image');
            Service::factory()->count(4)->create(['service_category_id' => $category->id]);
            $ids[] = $category->id;
        }
        $idList = implode(', ', $ids);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson($this->url('home'))->assertOk()->assertJsonCount(6, 'data.sections.0.items');

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $from = fn (string $table) => $queries->filter(fn (string $sql) => str_contains($sql, "from `{$table}`") || str_contains($sql, "from \"{$table}\""));

        // One categories query and one services query — never one per card.
        $this->assertCount(1, $from('service_categories'));
        $this->assertCount(1, $from('services'));

        // Category images are eager-loaded in one query keyed by every
        // category id (the page/section's own media queries are unrelated
        // and constant). Per-category lookups would show as `model_id = ?`.
        $this->assertCount(1, $from('media')->filter(fn (string $sql) => str_contains($sql, "`model_id` in ({$idList})") || str_contains($sql, "\"model_id\" in ({$idList})")));
        $this->assertCount(0, $from('media')->filter(fn (string $sql) => str_contains($sql, 'model_id` = ?') || str_contains($sql, 'model_id" = ?')));
    }

    // ── Page-level SEO columns ────────────────────────────────────────────

    public function test_page_returns_stored_seo_columns_in_both_locales(): void
    {
        Page::factory()->create([
            'key' => 'home',
            'label' => 'Home',
            'status' => ContentStatus::Published,
            'meta_title' => ['en' => 'Example Site — Home', 'ar' => 'موقع مثال — الرئيسية'],
            'meta_description' => ['en' => 'Digital impact.', 'ar' => 'تأثير رقمي.'],
        ]);

        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.meta_title', 'Example Site — Home')
            ->assertJsonPath('data.meta_description', 'Digital impact.');

        $this->getJson($this->url('home').'?lang=ar')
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

        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.canonical_url', null)
            ->assertJsonPath('data.alternates', []);
    }

    public function test_canonical_url_follows_the_requested_locale(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/about-us', 'ar' => '/ar/about-us'],
        ]);

        $base = rtrim((string) config('seo.public_base_url'), '/');

        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.canonical_url', $base.'/en/about-us');

        $this->getJson($this->url('about-us').'?lang=ar')
            ->assertOk()
            ->assertJsonPath('data.canonical_url', $base.'/ar/about-us');
    }

    public function test_an_explicit_canonical_url_wins_over_the_public_path(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/about-us'],
            'canonical_url' => 'https://example.test/canonical',
        ]);

        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.canonical_url', 'https://example.test/canonical');
    }

    public function test_alternates_list_one_absolute_url_per_available_locale(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'public_path' => ['en' => '/en/about-us', 'ar' => '/ar/about-us'],
        ]);

        $base = rtrim((string) config('seo.public_base_url'), '/');

        $this->getJson($this->url('about-us'))
            ->assertOk()
            ->assertJsonPath('data.alternates', [
                ['hreflang' => 'ar', 'url' => $base.'/ar/about-us'],
                ['hreflang' => 'en', 'url' => $base.'/en/about-us'],
            ]);
    }

    public function test_robots_reports_index_for_an_indexable_page(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'is_indexable' => true,
        ]);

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
            'section_key' => 'partners',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        PageSectionItem::factory()->forSection($section)->create([
            'title' => ['en' => 'A Partner'],
            'status' => ContentStatus::Published,
        ]);

        $this->getJson($this->url('home'))
            ->assertOk()
            ->assertJsonPath('data.title', 'Home')
            ->assertJsonPath('data.meta_title', 'Example Site — Home')
            ->assertJsonCount(1, 'data.sections')
            ->assertJsonPath('data.sections.0.section_key', 'partners')
            ->assertJsonCount(1, 'data.sections.0.items')
            ->assertJsonPath('data.sections.0.items.0.title', 'A Partner');
    }
}
