<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Services\Pages\ServicesPageCatalog;
use Database\Seeders\CmsSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\ServicesPageSeeder;
use Database\Seeders\ServicesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * GET /api/public/pages/services against design/Services.png: pins which
 * section_key each design block is and in what order, the title/subtitle/
 * body semantics per block, that every block is non-empty straight after
 * seeding in both locales, that the category cards are composed live from
 * service_categories/services (never copied into the CMS) with the `key`
 * and `default_category_key` the category-switching flow relies on, that
 * the same endpoint's `?category_key=`/`?page=`/`?per_page=` select and
 * page through the selected category's services as the page-level
 * `categories` + `services` keys, and that nothing queries per card or per
 * service.
 */
class ServicesPageDesignSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/services';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(ServicesSeeder::class);
        $this->seed(ServicesPageSeeder::class);
    }

    /** @return array<string, mixed> The section payload for one section_key. */
    private function section(string $key, string $locale = 'en'): array
    {
        $response = $this->getJson(self::URL.'?lang='.$locale)->assertOk();

        $section = collect($response->json('data.sections'))->firstWhere('section_key', $key);

        $this->assertNotNull($section, "Section '{$key}' is missing from the Services response.");

        return $section;
    }

    private function sectionModel(string $key): PageSection
    {
        $page = Page::query()->where('key', 'services')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $key)->firstOrFail();
    }

    // ── Section map ────────────────────────────────────────────────────────

    public function test_every_design_block_is_present_in_design_order(): void
    {
        $sections = collect($this->getJson(self::URL)->assertOk()->json('data.sections'));

        $this->assertSame(['hero', 'categories', 'ready_to_build'], $sections->pluck('section_key')->all());
        $this->assertSame($sections->count(), $sections->pluck('sort_order')->unique()->count(), 'Services sections must not share a sort_order.');
        $this->assertSame(['services'], $sections->pluck('page_key')->unique()->all());
    }

    public function test_every_section_keeps_the_generic_envelope(): void
    {
        foreach ($this->getJson(self::URL)->assertOk()->json('data.sections') as $section) {
            $this->assertSame(
                ['id', 'page_key', 'section_key', 'title', 'subtitle', 'body', 'sub_body', 'button_text', 'button_url', 'data', 'items', 'sort_order', 'media'],
                array_keys($section),
                "{$section['section_key']} changed the section envelope."
            );
        }
    }

    public function test_the_earlier_placeholder_sections_are_no_longer_published(): void
    {
        // Rows from the starter-kit layout may still exist in an older
        // database; they must stay out of the response either way.
        $page = Page::query()->where('key', 'services')->firstOrFail();
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'benefits', 'sort_order' => 20]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'cta', 'sort_order' => 21]);

        $keys = collect($this->getJson(self::URL)->assertOk()->json('data.sections'))->pluck('section_key')->all();

        $this->assertSame(['hero', 'categories', 'ready_to_build'], $keys);
    }

    // ── Hero ───────────────────────────────────────────────────────────────

    public function test_hero_maps_the_headline_onto_title_and_the_paragraph_onto_body(): void
    {
        $hero = $this->section('hero');

        $this->assertSame('Solutions That Drive Growth.', $hero['title']);
        $this->assertNull($hero['subtitle'], 'The Services hero has a single headline — no subtitle.');
        $this->assertSame('From technology and data to design and digital marketing, we deliver integrated solutions built around your business goals.', $hero['body']);
        $this->assertSame([], $hero['items']);

        $ar = $this->section('hero', 'ar');
        $this->assertSame('حلول تدفع النمو.', $ar['title']);
        $this->assertNull($ar['subtitle']);
        $this->assertNotEmpty($ar['body']);
    }

    // ── Category cards ─────────────────────────────────────────────────────

    public function test_categories_returns_one_card_per_seeded_category_with_its_service_names(): void
    {
        $section = $this->section('categories');

        // Nothing editorial except the shared "Let's Talk" button.
        $this->assertNull($section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertNull($section['body']);
        $this->assertSame("Let's Talk", $section['button_text']);
        $this->assertSame('/contact-us', $section['button_url']);
        $this->assertSame([], $section['items']);

        $cards = $this->getJson(self::URL)->assertOk()->json('data.categories');
        $this->assertSame(
            ['technology-solutions', 'digital-marketing', 'data-business-intelligence', 'design-digital-experience'],
            array_column($cards, 'key')
        );
        $this->assertSame(
            ['Technology Solutions', 'Digital Marketing', 'Data & Business Intelligence', 'Design & Digital Experience'],
            array_column($cards, 'title')
        );

        foreach ($cards as $card) {
            $this->assertSame(['id', 'key', 'title', 'image_url', 'images', 'list-services', 'selected'], array_keys($card));
            $this->assertIsInt($card['id']);
            $this->assertStringStartsWith('http', $card['image_url']);
            $this->assertStringContainsString("{$card['key']}-placeholder.svg", $card['image_url']);
            $this->assertSame(['hero_image', 'vector'], array_keys($card['images']));
            $this->assertNull($card['images']['vector'], 'The seeded legacy placeholder is not a vector.');
            $this->assertNotEmpty($card['list-services'], "{$card['key']} card lists no services.");
            foreach ($card['list-services'] as $service) {
                $this->assertSame(['id', 'title'], array_keys($service), 'Cards list service names only.');
            }
        }
        $this->assertSame(1, collect($cards)->where('selected', true)->count());
        $this->assertTrue($cards[0]['selected']);

        $this->assertSame(
            ['Multi-Channel Media Buying', 'Content & Moderation', 'Marketing Analytics', 'Mobile Attribution'],
            array_column($cards[1]['list-services'], 'title')
        );

        $ar = $this->getJson(self::URL.'?lang=ar')->assertOk();
        $ar->assertJsonPath('data.sections.1.button_text', 'لنتحدث')
            ->assertJsonPath('data.categories.1.title', 'التسويق الرقمي')
            ->assertJsonPath('data.categories.1.list-services.0.title', 'شراء الوسائط متعددة القنوات');
    }

    public function test_default_category_key_is_the_first_published_category_in_sort_order(): void
    {
        $section = $this->section('categories');

        $this->assertSame('technology-solutions', $section['data']['default_category_key']);
        $this->assertTrue($this->getJson(self::URL)->json('data.categories.0.selected'));

        // Re-ordering in the Service Categories dashboard moves the default —
        // the frontend reads the key, never a hard-coded category.
        ServiceCategory::query()->where('key', 'digital-marketing')->update(['sort_order' => 0]);

        $section = $this->section('categories');
        $this->assertSame('digital-marketing', $section['data']['default_category_key']);
        $this->assertSame('digital-marketing', $this->getJson(self::URL)->json('data.categories.0.key'));
        $this->assertTrue($this->getJson(self::URL)->json('data.categories.0.selected'));
    }

    public function test_default_category_key_is_null_when_no_category_is_published(): void
    {
        ServiceCategory::query()->update(['status' => ContentStatus::Draft]);

        $section = $this->section('categories');

        $this->assertSame([], $this->getJson(self::URL)->json('data.categories'));
        $this->assertNull($section['data']['default_category_key']);
    }

    public function test_cards_follow_category_publishing_ordering_and_soft_deletes(): void
    {
        ServiceCategory::query()->where('key', 'design-digital-experience')->update(['status' => ContentStatus::Draft]);
        ServiceCategory::query()->where('key', 'data-business-intelligence')->firstOrFail()->delete();
        ServiceCategory::query()->where('key', 'digital-marketing')->update(['sort_order' => 0]);

        $this->assertSame(['digital-marketing', 'technology-solutions'], array_column($this->getJson(self::URL)->json('data.categories'), 'key'));

        // A category published in its dashboard appears as a card with no CMS work.
        $new = ServiceCategory::factory()->create(['key' => 'consulting', 'name' => ['en' => 'Consulting', 'ar' => 'الاستشارات'], 'sort_order' => 99]);
        $this->assertSame(['digital-marketing', 'technology-solutions', 'consulting'], array_column($this->getJson(self::URL)->json('data.categories'), 'key'));

        $new->update(['status' => ContentStatus::Archived]);
        $this->assertSame(['digital-marketing', 'technology-solutions'], array_column($this->getJson(self::URL)->json('data.categories'), 'key'));
    }

    public function test_card_lists_only_published_services_of_that_category_in_sort_order(): void
    {
        $marketing = ServiceCategory::query()->where('key', 'digital-marketing')->firstOrFail();

        Service::query()->where('service_category_id', $marketing->id)->where('title->en', 'Content & Moderation')->update(['status' => ContentStatus::Draft]);
        Service::query()->where('service_category_id', $marketing->id)->where('title->en', 'Mobile Attribution')->update(['sort_order' => 0]);
        Service::query()->where('service_category_id', $marketing->id)->where('title->en', 'Marketing Analytics')->firstOrFail()->delete();

        $card = collect($this->getJson(self::URL)->json('data.categories'))->firstWhere('key', 'digital-marketing');
        $this->assertSame(['Mobile Attribution', 'Multi-Channel Media Buying'], array_column($card['list-services'], 'title'));

        // A service published in the Services dashboard appears in its card automatically.
        Service::factory()->create(['service_category_id' => $marketing->id, 'title' => ['en' => 'SEO', 'ar' => 'تحسين محركات البحث'], 'sort_order' => 50]);
        $card = collect($this->getJson(self::URL)->json('data.categories'))->firstWhere('key', 'digital-marketing');
        $this->assertSame(['Mobile Attribution', 'Multi-Channel Media Buying', 'SEO'], array_column($card['list-services'], 'title'));
    }

    public function test_categories_ignores_stray_page_section_item_rows(): void
    {
        PageSectionItem::factory()->create([
            'page_section_id' => $this->sectionModel('categories')->id,
            'title' => ['en' => 'Not a category', 'ar' => 'ليست فئة'],
            'status' => ContentStatus::Published,
        ]);

        $this->assertSame(4, ServiceCategory::query()->published()->count());
        $this->assertCount(4, $this->getJson(self::URL)->json('data.categories'));
        $this->assertNotContains('Not a category', array_column($this->getJson(self::URL)->json('data.categories'), 'title'));
    }

    public function test_page_does_not_query_per_category_or_per_service(): void
    {
        $categoryIds = implode(', ', ServiceCategory::query()->ordered()->pluck('id')->all());
        $serviceIds = implode(', ', Service::query()->where('service_category_id', ServiceCategory::query()->where('key', 'technology-solutions')->value('id'))->ordered()->limit(6)->pluck('id')->all());

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson(self::URL)->assertOk();

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $from = fn (string $table) => $queries->filter(fn (string $sql) => str_contains($sql, "from `{$table}`") || str_contains($sql, "from \"{$table}\""));

        // One categories query serves the cards, the selected category AND
        // `default_category_key` — the section reuses the page's result.
        $this->assertCount(1, $from('service_categories'));
        // The cards' service names (1) plus the paginated list's count (1)
        // and page (1) — never one per card or per row.
        $this->assertCount(3, $from('services'));
        // Category card images in one query keyed by every category id, and
        // this page's service images in one query keyed by exactly its ids.
        $this->assertCount(1, $from('media')->filter(fn (string $sql) => str_contains($sql, "`model_id` in ({$categoryIds})") || str_contains($sql, "\"model_id\" in ({$categoryIds})")));
        $this->assertCount(1, $from('media')->filter(fn (string $sql) => str_contains($sql, "`model_id` in ({$serviceIds})") || str_contains($sql, "\"model_id\" in ({$serviceIds})")));
        $this->assertCount(0, $from('media')->filter(fn (string $sql) => str_contains($sql, 'model_id` = ?') || str_contains($sql, 'model_id" = ?')));
    }

    // ── Selected category & paginated services ─────────────────────────────

    public function test_default_load_selects_the_first_category_and_lists_its_first_page(): void
    {
        $data = $this->getJson(self::URL)->assertOk()->json('data');

        $this->assertSame(['hero', 'categories', 'ready_to_build'], array_column($data['sections'], 'section_key'));
        $this->assertSame(['categories', 'services'], array_slice(array_keys($data), -2), 'The Services keys follow `sections` at page level.');
        $this->assertArrayNotHasKey('selected_category', $data);

        $technology = ServiceCategory::query()->where('key', 'technology-solutions')->firstOrFail();
        $selectedCategory = collect($data['categories'])->firstWhere('selected', true);
        $this->assertSame($technology->id, $selectedCategory['id']);
        $this->assertSame('technology-solutions', $selectedCategory['key']);
        $this->assertSame($selectedCategory['key'], collect($data['sections'])->firstWhere('section_key', 'categories')['data']['default_category_key']);

        $this->assertSame(['data', 'meta', 'links'], array_keys($data['services']));
        $this->assertSame(6, ServicesPageCatalog::DEFAULT_PER_PAGE);
        $this->assertSame(['current_page' => 1, 'last_page' => 2, 'per_page' => 6, 'total' => 9], $data['services']['meta']);
        $this->assertSame(
            ['Web & Mobile Development', 'Workflow Automation', 'ERP & CRM', 'Network Implementation', 'Systems Administration', 'IT Outsourcing'],
            array_column($data['services']['data'], 'title')
        );
    }

    public function test_service_item_carries_everything_a_service_block_renders(): void
    {
        $item = $this->getJson(self::URL.'?category_key=digital-marketing')->assertOk()->json('data.services.data.0');

        $this->assertSame(['id', 'title', 'description', 'features', 'image_url', 'images', 'cta_link'], array_keys($item));
        $this->assertIsInt($item['id']);
        $this->assertSame('Multi-Channel Media Buying', $item['title']);
        $this->assertStringStartsWith('Pulvent plan and optimize paid campaigns', $item['description']);
        $this->assertSame(['Audience Targeting', 'Campaign Optimization', 'Performance Tracking'], $item['features']);
        $this->assertStringStartsWith('http', $item['image_url']);
        $this->assertStringContainsString('digital-marketing-multi-channel-media-buying-placeholder.svg', $item['image_url']);
        // The legacy block image is the MAIN image, never the vector.
        $this->assertSame(['vector', 'main'], array_keys($item['images']));
        $this->assertSame($item['image_url'], $item['images']['main']);
        $this->assertNull($item['images']['vector']);
        // No per-service link seeded: the frontend falls back to the
        // `categories` section's button_url ("/contact-us").
        $this->assertNull($item['cta_link']);

        Service::query()->where('title->en', 'Multi-Channel Media Buying')->update(['cta_link' => 'https://example.test/talk']);
        $this->assertSame('https://example.test/talk', $this->getJson(self::URL.'?category_key=digital-marketing')->json('data.services.data.0.cta_link'));

        $ar = $this->getJson(self::URL.'?category_key=digital-marketing&lang=ar')->assertOk();
        $ar->assertJsonPath('data.categories.1.title', 'التسويق الرقمي')
            ->assertJsonPath('data.categories.1.selected', true)
            ->assertJsonPath('data.services.data.0.title', 'شراء الوسائط متعددة القنوات')
            ->assertJsonPath('data.services.data.0.features', ['استهداف الجمهور', 'تحسين الحملات', 'تتبع الأداء']);
    }

    public function test_category_key_switches_the_selected_category_and_lists_only_its_services(): void
    {
        $marketing = ServiceCategory::query()->where('key', 'digital-marketing')->firstOrFail();

        $response = $this->getJson(self::URL.'?category_key=digital-marketing&page=1&per_page=6')->assertOk();

        $response->assertJsonPath('data.categories.0.selected', false)
            ->assertJsonPath('data.categories.1.id', $marketing->id)
            ->assertJsonPath('data.categories.1.selected', true)
            ->assertJsonPath('data.services.meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 6, 'total' => 4]);
        $this->assertSame(
            ['Multi-Channel Media Buying', 'Content & Moderation', 'Marketing Analytics', 'Mobile Attribution'],
            array_column($response->json('data.services.data'), 'title')
        );

        // The rest of the page is unaffected by the selection.
        $this->assertSame(['hero', 'categories', 'ready_to_build'], array_column($response->json('data.sections'), 'section_key'));
        $this->assertCount(4, $response->json('data.categories'));
        $this->assertSame([], $response->json('data.sections.1.items'));
        $this->assertSame('technology-solutions', $response->json('data.sections.1.data.default_category_key'));
    }

    public function test_services_are_paged_with_links_back_to_the_same_page_endpoint(): void
    {
        $first = $this->getJson(self::URL.'?category_key=technology-solutions&per_page=4')->assertOk();
        $first->assertJsonCount(4, 'data.services.data')
            ->assertJsonPath('data.services.meta', ['current_page' => 1, 'last_page' => 3, 'per_page' => 4, 'total' => 9])
            ->assertJsonPath('data.services.links.prev', null);

        foreach (['first', 'last', 'next'] as $link) {
            $url = $first->json("data.services.links.{$link}");
            $this->assertStringContainsString('/api/public/pages/services?', $url, "links.{$link} must point back at the page endpoint.");
            $this->assertStringNotContainsString('/api/public/services', $url);
            $this->assertStringContainsString('category_key=technology-solutions', $url);
            $this->assertStringContainsString('per_page=4', $url);
        }
        $this->assertStringContainsString('page=2', $first->json('data.services.links.next'));
        $this->assertStringContainsString('page=3', $first->json('data.services.links.last'));

        $second = $this->getJson(self::URL.'?category_key=technology-solutions&per_page=4&page=2')->assertOk();
        $second->assertJsonPath('data.categories.0.selected', true)
            ->assertJsonPath('data.services.meta.current_page', 2)
            ->assertJsonCount(4, 'data.services.data');
        $this->assertSame(['Systems Administration', 'IT Outsourcing', 'Cloud & Hosting', 'VoIP Solutions'], array_column($second->json('data.services.data'), 'title'));
        $this->assertStringContainsString('page=1', $second->json('data.services.links.prev'));

        $third = $this->getJson(self::URL.'?category_key=technology-solutions&per_page=4&page=3')->assertOk();
        $this->assertSame(['AI Solutions'], array_column($third->json('data.services.data'), 'title'));
        $third->assertJsonPath('data.services.links.next', null);
    }

    public function test_per_page_is_clamped_to_a_sane_range(): void
    {
        $this->getJson(self::URL.'?per_page=500')->assertOk()->assertJsonPath('data.services.meta.per_page', ServicesPageCatalog::MAX_PER_PAGE);
        $this->getJson(self::URL.'?per_page=0')->assertOk()->assertJsonPath('data.services.meta.per_page', 1);
        $this->getJson(self::URL.'?per_page=abc')->assertOk()->assertJsonPath('data.services.meta.per_page', ServicesPageCatalog::DEFAULT_PER_PAGE);
    }

    public function test_services_list_follows_service_publishing_ordering_and_soft_deletes(): void
    {
        $marketing = ServiceCategory::query()->where('key', 'digital-marketing')->firstOrFail();
        Service::query()->where('service_category_id', $marketing->id)->where('title->en', 'Content & Moderation')->update(['status' => ContentStatus::Draft]);
        Service::query()->where('service_category_id', $marketing->id)->where('title->en', 'Mobile Attribution')->update(['sort_order' => 0]);
        Service::query()->where('service_category_id', $marketing->id)->where('title->en', 'Marketing Analytics')->firstOrFail()->delete();

        $response = $this->getJson(self::URL.'?category_key=digital-marketing')->assertOk();

        $this->assertSame(['Mobile Attribution', 'Multi-Channel Media Buying'], array_column($response->json('data.services.data'), 'title'));
        $response->assertJsonPath('data.services.meta.total', 2)
            ->assertJsonMissingPath('data.services.data.0.status')
            ->assertJsonMissingPath('data.services.data.0.service_category_id');
    }

    public function test_unknown_draft_or_soft_deleted_category_key_is_a_404(): void
    {
        ServiceCategory::query()->where('key', 'design-digital-experience')->update(['status' => ContentStatus::Draft]);
        ServiceCategory::query()->where('key', 'data-business-intelligence')->firstOrFail()->delete();

        $this->getJson(self::URL.'?category_key=does-not-exist')->assertNotFound()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Service category not found.');
        $this->getJson(self::URL.'?category_key=design-digital-experience')->assertNotFound();
        $this->getJson(self::URL.'?category_key=data-business-intelligence')->assertNotFound();
        // Translated names are never accepted as the identifier.
        $this->getJson(self::URL.'?category_key=Digital%20Marketing')->assertNotFound();

        // Without an explicit key the page still loads with the default.
        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.categories.0.selected', true);
    }

    public function test_default_selection_follows_dashboard_order(): void
    {
        ServiceCategory::query()->where('key', 'digital-marketing')->update(['sort_order' => 0]);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.categories.0.key', 'digital-marketing')
            ->assertJsonPath('data.categories.0.selected', true)
            ->assertJsonPath('data.sections.1.data.default_category_key', 'digital-marketing')
            ->assertJsonPath('data.services.data.0.title', 'Multi-Channel Media Buying');
    }

    public function test_an_empty_catalog_gives_a_null_selection_and_an_empty_first_page(): void
    {
        ServiceCategory::query()->update(['status' => ContentStatus::Draft]);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.categories', [])
            ->assertJsonPath('data.services.data', [])
            ->assertJsonPath('data.services.meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 6, 'total' => 0])
            ->assertJsonPath('data.sections.1.items', []);
    }

    public function test_other_pages_ignore_the_services_parameters_and_carry_no_services_keys(): void
    {
        foreach (['home', 'about-us'] as $pageKey) {
            $data = $this->getJson("/api/public/pages/{$pageKey}?category_key=does-not-exist&page=2&per_page=1")->assertOk()->json('data');

            $this->assertArrayNotHasKey('selected_category', $data, "{$pageKey} must not carry Services keys.");
            $this->assertArrayNotHasKey('categories', $data, "{$pageKey} must not carry Services keys.");
            $this->assertArrayNotHasKey('services', $data, "{$pageKey} must not carry Services keys.");
            $this->assertSame('sections', array_key_last($data));
            $this->assertNotEmpty($data['sections']);
        }
    }

    // ── Ready to Build ─────────────────────────────────────────────────────

    public function test_ready_to_build_returns_two_headlines_paragraph_image_and_button(): void
    {
        $section = $this->section('ready_to_build');

        $this->assertSame('Ready to Build', $section['title']);
        $this->assertSame('Something Better?', $section['subtitle']);
        $this->assertSame("Let's discuss your goals and find the right solution for your business.", $section['body']);
        $this->assertSame("Let's Build Together", $section['button_text']);
        $this->assertSame('/contact-us', $section['button_url']);
        $this->assertSame([], $section['items']);

        $this->assertNotNull($section['media']['image']);
        $this->assertStringStartsWith('http', $section['media']['image']['url']);
        $this->assertStringContainsString('services-ready-to-build-placeholder.svg', $section['media']['image']['url']);
        $this->assertSame('image', $section['media']['image']['collection']);

        $ar = $this->section('ready_to_build', 'ar');
        $this->assertSame('جاهز للبناء', $ar['title']);
        $this->assertSame('شيئًا أفضل؟', $ar['subtitle']);
        $this->assertNotEmpty($ar['body']);
        $this->assertSame('لنبنِ معًا', $ar['button_text']);
    }

    public function test_ready_to_build_image_is_the_sections_own_media_so_an_admin_upload_replaces_the_placeholder(): void
    {
        $section = $this->sectionModel('ready_to_build');
        $section->addMedia(UploadedFile::fake()->image('rocket.png'))->toMediaCollection('image');

        $this->assertStringContainsString('rocket.png', $this->section('ready_to_build')['media']['image']['url']);

        $this->seed(ServicesPageSeeder::class);

        $section->refresh();
        $this->assertSame(1, $section->getMedia('image')->count());
        $this->assertStringContainsString('rocket.png', $this->section('ready_to_build')['media']['image']['url']);
    }

    // ── Page meta ──────────────────────────────────────────────────────────

    public function test_page_seo_meta_is_seeded_in_both_locales(): void
    {
        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.key', 'services')
            ->assertJsonPath('data.meta_title', 'Services | Pulvent Technology & Digital Solutions')
            ->assertJsonPath('data.meta_description', 'Explore Pulvent services across technology, digital marketing, data, business intelligence, design, and digital experience.');

        $this->getJson(self::URL.'?lang=ar')->assertOk()
            ->assertJsonPath('data.meta_title', 'الخدمات | Pulvent للحلول التقنية والرقمية')
            ->assertJsonPath('data.meta_description', 'اكتشف خدمات Pulvent في التقنية والتسويق الرقمي والبيانات وذكاء الأعمال والتصميم والتجارب الرقمية.');
    }

    public function test_page_meta_backfills_only_blank_locales_and_never_overwrites_admin_values(): void
    {
        $page = Page::query()->where('key', 'services')->firstOrFail();
        $page->setTranslation('meta_title', 'en', 'Admin title');
        $page->forgetTranslation('meta_description', 'ar');
        $page->save();

        $this->seed(ServicesPageSeeder::class);

        $page->refresh();
        $this->assertSame('Admin title', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('الخدمات | Pulvent للحلول التقنية والرقمية', $page->getTranslation('meta_title', 'ar'));
        $this->assertSame('اكتشف خدمات Pulvent في التقنية والتسويق الرقمي والبيانات وذكاء الأعمال والتصميم والتجارب الرقمية.', $page->getTranslation('meta_description', 'ar'));
    }

    // ── Seeding ────────────────────────────────────────────────────────────

    public function test_reseeding_is_idempotent_for_sections_and_media(): void
    {
        $page = Page::query()->where('key', 'services')->firstOrFail();
        $sectionsBefore = PageSection::query()->where('page_id', $page->id)->count();
        $mediaBefore = $this->sectionModel('ready_to_build')->getMedia('image')->count();
        $updatedAt = $page->updated_at;

        $this->seed(PageSectionSeeder::class);
        $this->seed(ServicesPageSeeder::class);

        $this->assertSame($sectionsBefore, PageSection::query()->where('page_id', $page->id)->count());
        $this->assertSame($mediaBefore, $this->sectionModel('ready_to_build')->getMedia('image')->count());
        $this->assertTrue($updatedAt->equalTo($page->fresh()->updated_at), 'A page whose meta is already filled must not be rewritten.');
    }

    public function test_hero_seeded_with_the_starter_placeholder_copy_is_converged_to_the_design_copy(): void
    {
        $hero = $this->sectionModel('hero');
        $hero->data = array_merge($hero->data, [
            'title' => ['en' => 'Our Services', 'ar' => 'خدماتنا'],
            'body' => ['en' => 'Default placeholder content describing what is offered.', 'ar' => 'محتوى افتراضي مؤقت يصف ما يتم تقديمه.'],
        ]);
        $hero->save();

        $this->seed(ServicesPageSeeder::class);

        $this->assertSame('Solutions That Drive Growth.', $this->section('hero')['title']);
        $this->assertStringStartsWith('From technology and data', $this->section('hero')['body']);
    }

    public function test_admin_edited_hero_copy_is_left_untouched_by_the_legacy_transform(): void
    {
        $hero = $this->sectionModel('hero');
        $hero->data = array_merge($hero->data, [
            'title' => ['en' => 'Our Services', 'ar' => 'خدماتنا'],
            'body' => ['en' => 'An admin wrote this.', 'ar' => 'كتب هذا مسؤول.'],
        ]);
        $hero->save();

        $this->seed(ServicesPageSeeder::class);

        $this->assertSame('Our Services', $this->section('hero')['title']);
        $this->assertSame('An admin wrote this.', $this->section('hero')['body']);
    }

    public function test_admin_edited_ready_to_build_copy_survives_a_reseed(): void
    {
        $section = $this->sectionModel('ready_to_build');
        $section->data = array_merge($section->data, ['subtitle' => ['en' => 'Something Bigger?', 'ar' => 'شيئًا أكبر؟']]);
        $section->save();

        $this->seed(PageSectionSeeder::class);
        $this->seed(ServicesPageSeeder::class);

        $this->assertSame('Something Bigger?', $this->section('ready_to_build')['subtitle']);
    }
}
