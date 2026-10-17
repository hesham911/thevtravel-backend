<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Project;
use App\Models\Setting;
use App\Models\Testimonial;
use Database\Seeders\CmsSeeder;
use Database\Seeders\HomeSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\ProjectsSeeder;
use Database\Seeders\TestimonialsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * GET /api/public/pages/home for the lower design blocks of the Home page
 * (design/Home Page.png): Our Work, Our Working Process, Technology
 * Solutions, Payment Options, Future-Ready Insights, Client Reviews, Get In
 * Touch and Build the future with us. Pins which section_key each block is,
 * that every block is non-empty straight after seeding, that the business-
 * module blocks (projects, testimonials, contact details) are composed live
 * from their own tables — never copied into the CMS — and that they don't
 * query per card.
 */
class HomePageDesignSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/home';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(ProjectsSeeder::class);
        $this->seed(TestimonialsSeeder::class);
        $this->seed(HomeSeeder::class);
    }

    /** @return array<string, mixed> The section payload for one section_key. */
    private function section(string $key, string $locale = 'en'): array
    {
        $response = $this->getJson(self::URL.'?lang='.$locale)->assertOk();

        $section = collect($response->json('data.sections'))->firstWhere('section_key', $key);

        $this->assertNotNull($section, "Section '{$key}' is missing from the Home response.");

        return $section;
    }

    private function homeSectionModel(string $key): PageSection
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $key)->firstOrFail();
    }

    // ── Section map ────────────────────────────────────────────────────────

    public function test_every_design_block_is_present_in_design_order(): void
    {
        $sections = collect($this->getJson(self::URL)->assertOk()->json('data.sections'));
        $keys = $sections->pluck('section_key')->all();

        // `content` is the page-level SEO fallback, not a visual block — it
        // must trail every visual section and never share a sort_order.
        $this->assertSame('content', end($keys));
        $this->assertSame($sections->pluck('sort_order')->unique()->count(), $sections->count(), 'Home sections must not share a sort_order.');

        $this->assertSame([
            'hero', 'partners', 'our_services', 'technology_banner',
            'our_work', 'working_process', 'technology_highlights', 'payment_options',
            'insights', 'testimonials', 'get_in_touch', 'cta_banner', 'content',
        ], $keys);
    }

    // ── Our Work ───────────────────────────────────────────────────────────

    public function test_our_work_returns_cms_heading_cta_and_featured_projects_from_the_projects_table(): void
    {
        $section = $this->section('our_work');

        $this->assertSame('Our Work', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertStringStartsWith('From technology and marketing', $section['body']);
        $this->assertSame('Explore More', $section['button_text']);
        $this->assertSame('/projects', $section['button_url']);
        $this->assertSame('Explore More', $section['data']['cta_text']);
        $this->assertSame('/projects', $section['data']['cta_url']);

        // The 3 seeded projects are all featured — and none is a page_section_item.
        $this->assertCount(3, $section['items']);
        $this->assertSame(0, $this->homeSectionModel('our_work')->items()->count());

        $card = $section['items'][0];
        $this->assertSame('Kanun Network', $card['client_name']);
        $this->assertSame('Redefining Legal Learning with a Modern Digital Platform', $card['title']);
        $this->assertNotEmpty($card['description']);
        $this->assertSame('/projects/kanun-network', $card['route']);
        $this->assertStringStartsWith('http', $card['cover_url']);
        $this->assertStringContainsString('kanun-network-cover-placeholder.svg', $card['cover_url']);
    }

    public function test_our_work_shows_at_most_four_published_featured_projects_in_sort_order(): void
    {
        Project::query()->delete();

        Project::factory()->featured()->create(['client_name' => 'Fifth', 'sort_order' => 5]);
        Project::factory()->featured()->create(['client_name' => 'Second', 'sort_order' => 2]);
        Project::factory()->featured()->create(['client_name' => 'First', 'sort_order' => 1]);
        Project::factory()->featured()->create(['client_name' => 'Fourth', 'sort_order' => 4]);
        Project::factory()->featured()->create(['client_name' => 'Third', 'sort_order' => 3]);
        Project::factory()->featured()->draft()->create(['client_name' => 'Draft', 'sort_order' => 0]);
        Project::factory()->create(['client_name' => 'Not featured', 'sort_order' => 0]);

        $names = collect($this->section('our_work')['items'])->pluck('client_name')->all();

        $this->assertSame(['First', 'Second', 'Third', 'Fourth'], $names);
    }

    public function test_our_work_returns_only_the_selected_projects_when_fewer_than_four_are_featured(): void
    {
        Project::query()->delete();

        Project::factory()->featured()->create(['client_name' => 'Only one']);
        Project::factory()->count(3)->create();

        $names = collect($this->section('our_work')['items'])->pluck('client_name')->all();

        $this->assertSame(['Only one'], $names);
    }

    public function test_featuring_a_project_in_the_dashboard_adds_it_to_home_without_any_cms_record(): void
    {
        $this->assertCount(3, $this->section('our_work')['items']);

        $project = Project::factory()->create(['client_name' => 'Brand new', 'sort_order' => 99]);
        $this->assertCount(3, $this->section('our_work')['items']);

        $project->update(['is_featured' => true]);

        $names = collect($this->section('our_work')['items'])->pluck('client_name')->all();
        $this->assertSame(['Kanun Network', 'GIZ Platform', 'ATRA Agencies', 'Brand new'], $names);
        $this->assertSame(0, $this->homeSectionModel('our_work')->items()->count(), 'Projects must never be copied into page_section_items.');
    }

    public function test_our_work_does_not_query_per_project(): void
    {
        Project::query()->delete();
        $ids = [];
        foreach (range(1, 4) as $i) {
            $project = Project::factory()->featured()->create(['sort_order' => $i]);
            $project->addMedia(UploadedFile::fake()->image("p{$i}.png"))->toMediaCollection('cover');
            $ids[] = $project->id;
        }
        $idList = implode(', ', $ids);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertCount(4, $this->section('our_work')['items']);

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $from = fn (string $table) => $queries->filter(fn (string $sql) => str_contains($sql, "from `{$table}`") || str_contains($sql, "from \"{$table}\""));

        $this->assertCount(1, $from('projects'));
        $this->assertCount(1, $from('media')->filter(fn (string $sql) => str_contains($sql, "`model_id` in ({$idList})") || str_contains($sql, "\"model_id\" in ({$idList})")));
    }

    // ── Our Working Process ────────────────────────────────────────────────

    public function test_working_process_returns_six_structured_steps_in_order(): void
    {
        $section = $this->section('working_process');

        $this->assertSame('Our Working Process', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertStringStartsWith('A clear, structured approach', $section['body']);
        $this->assertCount(6, $section['items']);

        $this->assertSame([
            'Discovery & Strategy', 'Design & Prototyping', 'Development & Integration',
            'Testing & Quality Assurance', 'Launch & Deployment', 'Support & Warranty',
        ], collect($section['items'])->pluck('title')->all());

        $first = $section['items'][0];
        $this->assertNull($first['icon'], 'Working-process icons are uploads, not text slugs.');
        $this->assertStringContainsString('working-process-discovery-icon-placeholder.svg', $first['icon_image_url']);
        $this->assertSame('Understanding Your Vision', $first['subtitle']);
        $this->assertStringStartsWith('We start by understanding your business', $first['description']);
        $this->assertSame('During this stage, we:', $first['points_label']);
        $this->assertSame([
            'Define project goals & requirements',
            'Research users and market needs',
            'Plan the right product strategy',
        ], $first['points']);
        $this->assertStringContainsString('working-process-discovery-placeholder.svg', $first['image_url']);

        foreach ($section['items'] as $step) {
            $this->assertNotEmpty($step['subtitle'], "{$step['title']} has no subtitle");
            $this->assertNotEmpty($step['description'], "{$step['title']} has no description");
            $this->assertNotEmpty($step['points_label'], "{$step['title']} has no points label");
            $this->assertCount(3, $step['points'], "{$step['title']} has no points");
            $this->assertNotNull($step['icon_image_url'], "{$step['title']} has no tab icon");
            $this->assertNotNull($step['image_url'], "{$step['title']} has no illustration");
            $this->assertNotSame($step['icon_image_url'], $step['image_url'], "{$step['title']} icon and illustration must be different media");
            // The icon's active state is admin-uploaded, never seeded: the key
            // is always present so the frontend can fall back on the inactive
            // icon without probing for it.
            $this->assertArrayHasKey('icon_image_active_url', $step, "{$step['title']} is missing the active icon key");
            $this->assertNull($step['icon_image_active_url'], "{$step['title']} has no active icon uploaded yet");
        }
    }

    public function test_working_process_exposes_an_uploaded_active_tab_icon_without_touching_the_inactive_one(): void
    {
        $step = $this->homeSectionModel('working_process')->items()->ordered()->first();
        $inactiveId = $step->getFirstMedia('icon_image')->id;

        $step->addMedia(UploadedFile::fake()->image('discovery-icon-active.png', 64, 64))->toMediaCollection('icon_image_active');

        $items = $this->section('working_process')['items'];
        $first = $items[0];

        $step->refresh();
        $active = $step->getFirstMedia('icon_image_active');
        $this->assertSame('filament_public', $active->disk);
        $this->assertStringStartsWith('http', $first['icon_image_active_url'], 'Active icon URLs are absolutized like every other media URL.');
        $this->assertStringContainsString($active->file_name, $first['icon_image_active_url']);

        $this->assertSame($inactiveId, $step->getFirstMedia('icon_image')->id, 'Uploading the active icon must not replace the inactive one.');
        $this->assertStringContainsString('working-process-discovery-icon-placeholder.svg', $first['icon_image_url'], 'icon_image_url must still resolve the inactive icon.');
        $this->assertNotSame($first['icon_image_url'], $first['icon_image_active_url']);

        foreach (array_slice($items, 1) as $other) {
            $this->assertNull($other['icon_image_active_url'], "{$other['title']} must keep a null active icon");
            $this->assertNotNull($other['icon_image_url'], "{$other['title']} must keep its inactive icon");
        }
    }

    public function test_working_process_icon_and_illustration_are_separate_collections_on_the_public_disk(): void
    {
        $step = $this->homeSectionModel('working_process')->items()->ordered()->first();

        $icon = $step->getFirstMedia('icon_image');
        $illustration = $step->getFirstMedia('image');

        $this->assertNotNull($icon);
        $this->assertNotNull($illustration);
        $this->assertNotSame($icon->id, $illustration->id);
        $this->assertSame('filament_public', $icon->disk);
        $this->assertSame('filament_public', $illustration->disk);
    }

    public function test_working_process_steps_are_localized_including_their_bullet_points(): void
    {
        $first = $this->section('working_process', 'ar')['items'][0];

        $this->assertSame('الاكتشاف والاستراتيجية', $first['title']);
        $this->assertSame('فهم رؤيتك', $first['subtitle']);
        $this->assertSame('في هذه المرحلة نقوم بـ:', $first['points_label']);
        $this->assertSame('تحديد أهداف ومتطلبات المشروع', $first['points'][0]);
    }

    public function test_working_process_step_data_is_stored_on_the_page_section_item_row(): void
    {
        $step = $this->homeSectionModel('working_process')->items()->ordered()->first();

        $this->assertEquals(['en' => 'Understanding Your Vision', 'ar' => 'فهم رؤيتك'], $step->data['subtitle']);
        $this->assertCount(3, $step->data['points']);
        $this->assertEqualsCanonicalizing(['en', 'ar'], array_keys($step->data['points'][0]));
    }

    // ── Technology Solutions ───────────────────────────────────────────────

    public function test_technology_highlights_returns_cards_with_bullets_link_and_button_label(): void
    {
        $section = $this->section('technology_highlights');

        $this->assertSame('Technology Solutions', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertStringStartsWith('Comprehensive technology solutions', $section['body']);
        $this->assertSame('Start Your Project', $section['button_text']);
        $this->assertCount(2, $section['items']);

        $card = $section['items'][0];
        $this->assertSame('Web & Mobile Development', $card['title']);
        $this->assertSame('During this stage, we:', $card['points_label']);
        $this->assertSame(['Build responsive web portals', 'Develop intuitive iOS & Android applications', 'Create scalable, high-performance solutions'], $card['points']);
        $this->assertSame('/contact-us', $card['link']);
        $this->assertNotNull($card['image_url']);
    }

    // ── Payment Options ────────────────────────────────────────────────────

    public function test_payment_options_returns_heading_background_and_eight_logo_items(): void
    {
        $section = $this->section('payment_options');

        $this->assertSame('Payment Options', $section['title']);
        $this->assertNotEmpty($section['body']);
        $this->assertStringContainsString('payment-options-background-placeholder.svg', $section['media']['background']['url']);
        $this->assertStringStartsWith('http', $section['media']['background']['url']);

        $this->assertCount(8, $section['items']);
        $this->assertSame('Visa', $section['items'][0]['title']);

        foreach ($section['items'] as $method) {
            $this->assertStringContainsString('-placeholder.svg', $method['image_url'], "{$method['title']} has no logo");
        }
    }

    public function test_payment_option_media_lives_on_the_public_disk(): void
    {
        $section = $this->homeSectionModel('payment_options');

        $this->assertSame('filament_public', $section->getFirstMedia('background')->disk);
        $this->assertSame('filament_public', $section->items()->ordered()->first()->getFirstMedia('image')->disk);
    }

    // ── Future-Ready Insights ──────────────────────────────────────────────

    public function test_insights_returns_title_description_image_and_button_label(): void
    {
        $section = $this->section('insights');

        $this->assertSame('Future-Ready Insights', $section['title']);
        $this->assertStringStartsWith('Download our latest insights', $section['body']);
        $this->assertSame('Get the Guide', $section['button_text']);
        $this->assertStringContainsString('insights-guide-placeholder.svg', $section['media']['image']['url']);
        $this->assertSame('filament_public', $this->homeSectionModel('insights')->getFirstMedia('image')->disk);
    }

    /**
     * `sub_body` is a section-specific key (served under `data`, like
     * cta_text). A row seeded before it existed has no such key in its JSON
     * and is never rewritten, so the API must serve it as null rather than
     * omitting it — and once stored, serve the locale's value beside `body`.
     */
    public function test_insights_returns_sub_body_as_null_until_filled_and_localized_once_stored(): void
    {
        $model = $this->homeSectionModel('insights');
        $this->assertArrayNotHasKey('sub_body', $model->data);

        $section = $this->section('insights');
        $this->assertArrayHasKey('sub_body', $section);
        $this->assertNull($section['sub_body']);

        $data = $model->data;
        $data['sub_body'] = ['en' => 'Practical guidance you can act on.', 'ar' => 'إرشادات عملية يمكنك تطبيقها.'];
        $model->data = $data;
        $model->save();

        $english = $this->section('insights');
        $this->assertStringStartsWith('Download our latest insights', $english['body']);
        $this->assertSame('Practical guidance you can act on.', $english['sub_body']);

        $this->assertSame('إرشادات عملية يمكنك تطبيقها.', $this->section('insights', 'ar')['sub_body']);
    }

    // ── Client Reviews ─────────────────────────────────────────────────────

    public function test_testimonials_returns_cms_heading_and_published_testimonial_cards(): void
    {
        $section = $this->section('testimonials');

        $this->assertSame('Client Reviews', $section['title']);
        $this->assertNull($section['subtitle']);
        $this->assertStringStartsWith('Real experiences from clients', $section['body']);
        $this->assertCount(3, $section['items']);
        $this->assertSame(0, $this->homeSectionModel('testimonials')->items()->count(), 'Testimonials must never be copied into page_section_items.');

        $card = $section['items'][0];
        $this->assertSame(['id', 'author_name', 'author_role', 'review', 'rating', 'avatar_url'], array_keys($card));
        $this->assertSame('Placeholder Client 1', $card['author_name']);
        $this->assertSame(5, $card['rating']);
        $this->assertNotEmpty($card['review']);
        $this->assertStringStartsWith('http', $card['avatar_url']);
        $this->assertStringContainsString('testimonial-1-avatar-placeholder.svg', $card['avatar_url']);
    }

    public function test_testimonials_follow_publishing_sort_order_and_soft_deletes(): void
    {
        Testimonial::query()->delete();

        Testimonial::factory()->create(['author_name' => 'Second', 'sort_order' => 2]);
        Testimonial::factory()->create(['author_name' => 'First', 'sort_order' => 1]);
        Testimonial::factory()->draft()->create(['author_name' => 'Draft', 'sort_order' => 0]);
        $trashed = Testimonial::factory()->create(['author_name' => 'Trashed', 'sort_order' => 0]);
        $trashed->delete();

        $names = collect($this->section('testimonials')['items'])->pluck('author_name')->all();

        $this->assertSame(['First', 'Second'], $names);
    }

    public function test_publishing_a_testimonial_in_the_dashboard_adds_it_to_home_automatically(): void
    {
        $testimonial = Testimonial::factory()->draft()->create(['author_name' => 'New client', 'sort_order' => 99]);
        $this->assertCount(3, $this->section('testimonials')['items']);

        $testimonial->update(['status' => ContentStatus::Published]);

        $names = collect($this->section('testimonials')['items'])->pluck('author_name')->all();
        $this->assertSame(['Placeholder Client 1', 'Placeholder Client 2', 'Placeholder Client 3', 'New client'], $names);
    }

    public function test_testimonials_are_localized(): void
    {
        $card = $this->section('testimonials', 'ar')['items'][0];

        $this->assertSame('استبدل باسم ومنصب عميل حقيقي', $card['author_role']);
        $this->assertStringContainsString('رأي مؤقت', $card['review']);
    }

    public function test_testimonials_do_not_query_per_card(): void
    {
        Testimonial::query()->delete();
        $ids = [];
        foreach (range(1, 5) as $i) {
            $testimonial = Testimonial::factory()->create(['sort_order' => $i]);
            $testimonial->addMedia(UploadedFile::fake()->image("t{$i}.png"))->toMediaCollection('avatar');
            $ids[] = $testimonial->id;
        }
        $idList = implode(', ', $ids);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->assertCount(5, $this->section('testimonials')['items']);

        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $from = fn (string $table) => $queries->filter(fn (string $sql) => str_contains($sql, "from `{$table}`") || str_contains($sql, "from \"{$table}\""));

        $this->assertCount(1, $from('testimonials'));
        $this->assertCount(1, $from('media')->filter(fn (string $sql) => str_contains($sql, "`model_id` in ({$idList})") || str_contains($sql, "\"model_id\" in ({$idList})")));
    }

    // ── Get In Touch ───────────────────────────────────────────────────────

    public function test_get_in_touch_composes_contact_details_from_settings_and_the_contact_page_pin(): void
    {
        $section = $this->section('get_in_touch');

        $this->assertSame('Get In Touch', $section['title']);
        $this->assertSame('Contact Us', $section['button_text']);
        $this->assertSame('/contact-us', $section['button_url']);

        $this->assertSame('+20 120 252 252', $section['data']['phone']);
        $this->assertSame('mh3995945@gmail.com', $section['data']['email']);
        $this->assertSame('129 Othman Ibn Affan St., Al Nozha – Cairo - Egypt', $section['data']['address']);
        $this->assertNull($section['data']['map_url']);
        $this->assertSame(30.092, $section['data']['latitude']);
        $this->assertSame(31.3372, $section['data']['longitude']);

        // Nothing is duplicated into the Home section row itself.
        $stored = $this->homeSectionModel('get_in_touch')->data;
        $this->assertArrayNotHasKey('phone', $stored);
        $this->assertArrayNotHasKey('latitude', $stored);
    }

    public function test_get_in_touch_reflects_edits_to_the_single_sources_of_truth(): void
    {
        Setting::query()->where('key', 'contact_phones')->update([
            'value' => json_encode(['+20 100 000 0000'], JSON_THROW_ON_ERROR),
        ]);
        Setting::query()->where('key', 'contact_map_url')->update(['value' => 'https://maps.example/office']);

        $contactPage = Page::query()->where('key', 'contact-us')->firstOrFail();
        $content = PageSection::query()->where('page_id', $contactPage->id)->where('section_key', 'get_in_touch')->firstOrFail();
        $content->update(['data' => array_merge($content->data, ['latitude' => 31.2001, 'longitude' => 29.9187])]);

        $data = $this->section('get_in_touch')['data'];

        $this->assertSame('+20 100 000 0000', $data['phone']);
        $this->assertSame('https://maps.example/office', $data['map_url']);
        $this->assertSame(31.2001, $data['latitude']);
        $this->assertSame(29.9187, $data['longitude']);
    }

    public function test_get_in_touch_is_localized(): void
    {
        $section = $this->section('get_in_touch', 'ar');

        $this->assertSame('تواصل معنا', $section['title']);
        $this->assertSame('اتصل بنا', $section['button_text']);
        $this->assertSame('+20 120 252 252', $section['data']['phone']);
    }

    // ── Build the future with us ───────────────────────────────────────────

    public function test_cta_banner_returns_title_description_image_and_button(): void
    {
        $section = $this->section('cta_banner');

        $this->assertSame('Build the future with us.', $section['title']);
        $this->assertStringStartsWith('Join a team of passionate designers', $section['body']);
        $this->assertSame('Explore Careers', $section['button_text']);
        $this->assertSame('/careers', $section['button_url']);
        $this->assertSame('Explore Careers', $section['data']['cta_text']);
        $this->assertStringContainsString('cta-banner-placeholder.svg', $section['media']['image']['url']);
    }

    public function test_cta_banner_is_localized(): void
    {
        $section = $this->section('cta_banner', 'ar');

        $this->assertSame('ابنِ المستقبل معنا.', $section['title']);
        $this->assertSame('تصفح الوظائف', $section['button_text']);
    }

    // ── Field semantics: title / subtitle / body ───────────────────────────

    public function test_descriptive_paragraphs_live_in_body_and_subtitle_is_reserved_for_the_hero_eyebrow(): void
    {
        $sections = collect($this->getJson(self::URL)->assertOk()->json('data.sections'))->keyBy('section_key');

        $this->assertSame('Where', $sections['hero']['subtitle']);
        $this->assertSame('Ideas Become Digital Impact', $sections['hero']['title']);
        $this->assertStringStartsWith('We bridge the gap', $sections['hero']['body']);

        foreach (['our_services', 'our_work', 'working_process', 'technology_highlights', 'payment_options', 'insights', 'testimonials', 'cta_banner'] as $key) {
            $this->assertNull($sections[$key]['subtitle'], "{$key} must not carry a paragraph in subtitle");
            $this->assertNotEmpty($sections[$key]['body'], "{$key} must carry its description in body");
        }

        $ar = collect($this->getJson(self::URL.'?lang=ar')->assertOk()->json('data.sections'))->keyBy('section_key');
        $this->assertSame('حيث', $ar['hero']['subtitle']);
        $this->assertStringStartsWith('من التقنية والتسويق', $ar['our_services']['body']);
        $this->assertNull($ar['our_services']['subtitle']);
    }

    public function test_reseeding_moves_a_legacy_seeded_subtitle_paragraph_into_body(): void
    {
        $paragraph = [
            'en' => 'From technology and marketing to data and design, we provide the expertise your business needs to grow, adapt, and move forward.',
            'ar' => 'من التقنية والتسويق إلى البيانات والتصميم، نقدم الخبرة التي يحتاجها عملك للنمو والتكيف والمضي قدمًا.',
        ];

        // A row seeded under the old layout: paragraph in subtitle, no body.
        $section = $this->homeSectionModel('our_services');
        $section->forceFill(['data' => ['title' => ['en' => 'Our Services', 'ar' => 'خدماتنا'], 'subtitle' => $paragraph]])->save();

        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $data = $section->fresh()->data;
        $this->assertArrayNotHasKey('subtitle', $data);
        $this->assertEquals($paragraph, $data['body']);
        $this->assertSame('Our Services', $data['title']['en']);
    }

    public function test_reseeding_keeps_an_admin_written_subtitle_and_an_admin_edited_body(): void
    {
        $section = $this->homeSectionModel('our_work');
        $section->forceFill(['data' => array_merge($section->data, [
            'subtitle' => ['en' => 'Selected case studies', 'ar' => 'دراسات حالة مختارة'],
            'body' => ['en' => 'An admin-written description', 'ar' => 'وصف كتبه المسؤول'],
        ])])->save();

        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $data = $section->fresh()->data;
        $this->assertSame('Selected case studies', $data['subtitle']['en']);
        $this->assertSame('An admin-written description', $data['body']['en']);
    }

    public function test_reseeding_drops_a_stale_seeded_subtitle_but_keeps_an_admin_edited_body(): void
    {
        $section = $this->homeSectionModel('working_process');
        $section->forceFill(['data' => array_merge($section->data, [
            'subtitle' => ['en' => 'A clear, structured approach that turns your ideas into reliable digital solutions.', 'ar' => 'منهجية واضحة ومنظمة تحوّل أفكارك إلى حلول رقمية موثوقة.'],
            'body' => ['en' => 'Our six-step delivery method', 'ar' => 'منهجيتنا المكونة من ست خطوات'],
        ])])->save();

        $this->seed(HomeSeeder::class);

        $data = $section->fresh()->data;
        $this->assertArrayNotHasKey('subtitle', $data);
        $this->assertSame('Our six-step delivery method', $data['body']['en']);
    }

    // ── Seeder safety ──────────────────────────────────────────────────────

    public function test_reseeding_is_idempotent_and_never_duplicates_items_or_media(): void
    {
        $countItems = fn (): int => PageSectionItem::query()->count();
        $countMedia = fn (): int => DB::table('media')->count();

        $items = $countItems();
        $media = $countMedia();

        $this->seed(PageSectionSeeder::class);
        $this->seed(ProjectsSeeder::class);
        $this->seed(TestimonialsSeeder::class);
        $this->seed(HomeSeeder::class);

        $this->assertSame($items, $countItems());
        $this->assertSame($media, $countMedia());
        $this->assertSame(3, Project::query()->count());
        $this->assertSame(3, Testimonial::query()->count());
    }

    public function test_reseeding_keeps_admin_uploaded_section_and_item_images(): void
    {
        $insights = $this->homeSectionModel('insights');
        $insights->clearMediaCollection('image');
        $insights->addMedia(UploadedFile::fake()->image('real-guide.png'))->toMediaCollection('image');

        $step = $this->homeSectionModel('working_process')->items()->ordered()->first();
        $step->clearMediaCollection('icon_image');
        $step->addMedia(UploadedFile::fake()->image('real-icon.png'))->toMediaCollection('icon_image');

        $visa = $this->homeSectionModel('payment_options')->items()->ordered()->first();
        $visa->clearMediaCollection('image');
        $visa->addMedia(UploadedFile::fake()->image('real-visa.png'))->toMediaCollection('image');

        $project = Project::query()->where('client_name', 'Kanun Network')->firstOrFail();
        $project->clearMediaCollection('cover');
        $project->addMedia(UploadedFile::fake()->image('real-cover.png'))->toMediaCollection('cover');

        $this->seed(ProjectsSeeder::class);
        $this->seed(HomeSeeder::class);

        $this->assertSame('real-guide.png', $insights->fresh()->getFirstMedia('image')->file_name);
        $this->assertSame('real-icon.png', $step->fresh()->getFirstMedia('icon_image')->file_name);
        $this->assertStringContainsString('working-process-discovery-placeholder.svg', $step->fresh()->getFirstMedia('image')->file_name);
        $this->assertSame('real-visa.png', $visa->fresh()->getFirstMedia('image')->file_name);
        $this->assertSame('real-cover.png', $project->fresh()->getFirstMedia('cover')->file_name);
    }

    public function test_reseeding_backfills_new_copy_keys_without_overwriting_admin_edits(): void
    {
        $ourWork = $this->homeSectionModel('our_work');
        $ourWork->update(['data' => array_merge($ourWork->data, ['cta_text' => ['en' => 'See everything', 'ar' => 'شاهد الكل']])]);

        $this->seed(PageSectionSeeder::class);

        $section = $this->section('our_work');
        $this->assertSame('See everything', $section['button_text']);
        $this->assertSame('/projects', $section['button_url']);
    }
}
