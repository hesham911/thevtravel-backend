<?php

namespace Tests\Feature\Cms;

use App\Enums\ContentStatus;
use App\Enums\SettingValueType;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Setting;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The one-off data migration that clears what the removed Services,
 * Projects and Careers modules left in the shared CMS tables. It is invoked
 * directly here: RefreshDatabase runs every migration before a test seeds
 * anything, so the rows it targets only exist afterwards.
 *
 * Pins that it removes exactly those pages (child-before-parent, since
 * page_sections.page_id is ON DELETE RESTRICT), takes their media rows with
 * them, prunes only the dead footer quick links rather than the whole
 * setting, and leaves every retained page, section and setting alone.
 */
class LegacyModuleCmsRemnantsMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migrate(): void
    {
        (require database_path('migrations/2026_10_22_010302_remove_legacy_module_cms_remnants.php'))->up();
    }

    private function page(string $key): Page
    {
        return Page::factory()->create(['key' => $key, 'status' => ContentStatus::Published]);
    }

    public function test_it_removes_the_removed_modules_pages_with_their_sections_items_and_media(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $services = $this->page('services');
        $section = PageSection::factory()->create(['page_id' => $services->id, 'section_key' => 'ready_to_build']);
        $item = PageSectionItem::factory()->forSection($section)->create();
        app(MediaUploadService::class)->upload($section, UploadedFile::fake()->image('rocket.png'), 'image');

        $this->page('projects');
        $this->page('jobs');

        $this->migrate();

        $this->assertDatabaseMissing('pages', ['key' => 'services']);
        $this->assertDatabaseMissing('pages', ['key' => 'projects']);
        $this->assertDatabaseMissing('pages', ['key' => 'jobs']);
        $this->assertDatabaseMissing('page_sections', ['id' => $section->id]);
        $this->assertDatabaseMissing('page_section_items', ['id' => $item->id]);
        $this->assertDatabaseMissing('media', ['model_type' => 'page_section', 'model_id' => $section->id]);
    }

    public function test_it_leaves_every_retained_page_and_its_content_untouched(): void
    {
        $home = $this->page('home');
        $section = PageSection::factory()->create(['page_id' => $home->id, 'section_key' => 'hero']);
        $item = PageSectionItem::factory()->forSection($section)->create();
        $this->page('services');

        $this->migrate();

        $this->assertDatabaseHas('pages', ['id' => $home->id, 'key' => 'home']);
        $this->assertDatabaseHas('page_sections', ['id' => $section->id]);
        $this->assertDatabaseHas('page_section_items', ['id' => $item->id]);
    }

    public function test_it_drops_the_solutions_heading_and_only_the_dead_footer_quick_links(): void
    {
        Setting::factory()->inGroup('footer')->create([
            'key' => 'footer_solutions_title',
            'value' => json_encode(['en' => 'Solution', 'ar' => 'الحلول'], JSON_UNESCAPED_UNICODE),
            'value_type' => SettingValueType::Json,
        ]);

        Setting::factory()->inGroup('footer')->create([
            'key' => 'footer_quick_links',
            'value' => json_encode([
                ['label' => ['en' => 'Home', 'ar' => 'الرئيسية'], 'url' => '/'],
                ['label' => ['en' => 'Services', 'ar' => 'الخدمات'], 'url' => '/services'],
                ['label' => ['en' => 'Our Work', 'ar' => 'أعمالنا'], 'url' => '/projects'],
                ['label' => ['en' => 'Careers', 'ar' => 'الوظائف'], 'url' => '/careers'],
                ['label' => ['en' => 'Contact Us', 'ar' => 'اتصل بنا'], 'url' => '/contact-us'],
            ], JSON_UNESCAPED_UNICODE),
            'value_type' => SettingValueType::Json,
        ]);

        $this->migrate();

        $this->assertDatabaseMissing('settings', ['key' => 'footer_solutions_title']);

        $links = json_decode(Setting::query()->where('key', 'footer_quick_links')->value('value'), true);

        $this->assertSame(['/', '/contact-us'], array_column($links, 'url'));
        $this->assertSame(['Home', 'Contact Us'], array_column(array_column($links, 'label'), 'en'));
    }

    public function test_a_quick_links_value_that_is_not_a_list_is_left_alone(): void
    {
        Setting::factory()->inGroup('footer')->create([
            'key' => 'footer_quick_links',
            'value' => 'Quick Links',
            'value_type' => SettingValueType::String,
        ]);

        $this->migrate();

        $this->assertSame('Quick Links', Setting::query()->where('key', 'footer_quick_links')->value('value'));
    }

    public function test_running_it_again_on_an_already_clean_database_changes_nothing(): void
    {
        $home = $this->page('home');
        PageSection::factory()->create(['page_id' => $home->id, 'section_key' => 'hero']);

        $this->migrate();

        $pages = Page::query()->count();
        $sections = PageSection::query()->count();
        $settings = Setting::query()->count();

        $this->migrate();

        $this->assertSame($pages, Page::query()->count());
        $this->assertSame($sections, PageSection::query()->count());
        $this->assertSame($settings, Setting::query()->count());
    }
}
