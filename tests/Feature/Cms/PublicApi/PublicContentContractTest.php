<?php

namespace Tests\Feature\Cms\PublicApi;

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
 * Two contracts the public CMS surface has to hold:
 *
 * 1. Both page endpoints expose the SAME set of sections — published AND still
 *    declared by the ContentDefinitionRegistry. `/pages/{slug}` already
 *    filtered on the registry; `/pages/{key}/sections` did not, so a legacy row
 *    that had been dropped from the definitions still leaked out of it.
 *
 * 2. Every media/image value the API publishes is a URL another host can
 *    actually fetch — never a raw storage path.
 */
class PublicContentContractTest extends TestCase
{
    use RefreshDatabase;

    private const LEGACY_KEY = 'removed_legacy_section';

    private function pageUrl(string $key): string
    {
        return "/api/public/pages/{$key}";
    }

    private function sectionsUrl(string $key): string
    {
        return "/api/public/pages/{$key}/sections";
    }

    private function publishedPage(string $key = 'home'): Page
    {
        return Page::factory()->create(['key' => $key, 'status' => ContentStatus::Published]);
    }

    /**
     * One registered published section and one unregistered published section
     * on the same page. Both endpoints must expose only the registered one.
     */
    private function seedRegisteredAndLegacySections(Page $page): array
    {
        $registered = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published,
            'sort_order' => 1,
        ]);

        $legacy = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => self::LEGACY_KEY,
            'status' => ContentStatus::Published,
            'sort_order' => 2,
        ]);

        return [$registered, $legacy];
    }

    // ─── Registry filtering consistency ──────────────────────────────────────

    public function test_page_endpoint_exposes_only_registered_sections(): void
    {
        $page = $this->publishedPage();
        $this->seedRegisteredAndLegacySections($page);

        $keys = collect($this->getJson($this->pageUrl('home'))->assertOk()->json('data.sections'))
            ->pluck('section_key')
            ->all();

        $this->assertSame(['journeys_hero'], $keys);
    }

    public function test_sections_endpoint_exposes_only_registered_sections(): void
    {
        $page = $this->publishedPage();
        $this->seedRegisteredAndLegacySections($page);

        $keys = collect($this->getJson($this->sectionsUrl('home'))->assertOk()->json('data.sections'))
            ->pluck('section_key')
            ->all();

        $this->assertSame(['journeys_hero'], $keys);
    }

    public function test_both_endpoints_return_identical_section_payloads(): void
    {
        $page = $this->publishedPage();
        $this->seedRegisteredAndLegacySections($page);

        $fromPage = $this->getJson($this->pageUrl('home'))->assertOk()->json('data.sections');
        $fromSections = $this->getJson($this->sectionsUrl('home'))->assertOk()->json('data.sections');

        $this->assertSame($fromPage, $fromSections);
    }

    public function test_legacy_section_row_is_still_stored_after_being_filtered_out(): void
    {
        $page = $this->publishedPage();
        [, $legacy] = $this->seedRegisteredAndLegacySections($page);

        $this->getJson($this->pageUrl('home'))->assertOk();
        $this->getJson($this->sectionsUrl('home'))->assertOk();

        $this->assertDatabaseHas('page_sections', [
            'id' => $legacy->id,
            'section_key' => self::LEGACY_KEY,
            'status' => ContentStatus::Published->value,
        ]);
    }

    /** Draft filtering and ordering must survive on both endpoints too. */
    public function test_both_endpoints_agree_on_published_filtering_and_ordering(): void
    {
        $page = $this->publishedPage();
        PageSection::factory()->create([
            'page_id' => $page->id, 'section_key' => 'featured_journeys',
            'status' => ContentStatus::Published, 'sort_order' => 2,
        ]);
        PageSection::factory()->create([
            'page_id' => $page->id, 'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published, 'sort_order' => 1,
        ]);
        PageSection::factory()->create([
            'page_id' => $page->id, 'section_key' => 'transfer_banner',
            'status' => ContentStatus::Draft, 'sort_order' => 3,
        ]);

        $fromPage = collect($this->getJson($this->pageUrl('home'))->json('data.sections'))->pluck('section_key')->all();
        $fromSections = collect($this->getJson($this->sectionsUrl('home'))->json('data.sections'))->pluck('section_key')->all();

        $this->assertSame(['journeys_hero', 'featured_journeys'], $fromPage);
        $this->assertSame(['journeys_hero', 'featured_journeys'], $fromSections);
    }

    // ─── Public URLs, not filesystem paths ───────────────────────────────────

    private function assertIsPublicUrl(?string $value, string $label): void
    {
        $this->assertNotNull($value, "{$label} should not be null");
        $this->assertStringStartsWith('http', $value, "{$label} must be an absolute URL");
        $this->assertStringContainsString('/storage/', $value, "{$label} must be served from the public disk");
        $this->assertStringNotContainsString('storage/app', $value, "{$label} must not leak a filesystem path");
        $this->assertStringNotContainsString('app/private', $value, "{$label} must not point at the private disk");
    }

    public function test_page_section_media_urls_are_absolute_public_urls(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $page = $this->publishedPage();
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Published,
        ]);

        $media = app(MediaUploadService::class);
        $media->upload($section, UploadedFile::fake()->image('bg.jpg'), 'background');
        $media->upload($section, UploadedFile::fake()->image('icon.png'), 'icon');
        $media->uploadMultiple($section, [UploadedFile::fake()->image('g1.jpg')], 'gallery');

        $payload = $this->getJson($this->pageUrl('home'))->assertOk()->json('data.sections.0');

        $this->assertIsPublicUrl($payload['media']['background']['url'], 'section background');
        $this->assertIsPublicUrl($payload['media']['icon']['url'], 'section icon');
        $this->assertIsPublicUrl($payload['media']['gallery'][0]['url'], 'section gallery item');
    }

    public function test_page_section_item_image_url_is_an_absolute_public_url(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        // A section whose content is a list of rows: the hero's content is
        // fields, so a page_section_items row is only visible on another
        // section.
        $page = $this->publishedPage();
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'featured_journeys',
            'status' => ContentStatus::Published,
        ]);
        $item = PageSectionItem::factory()->create([
            'page_section_id' => $section->id,
            'status' => ContentStatus::Published,
        ]);

        app(MediaUploadService::class)->upload($item, UploadedFile::fake()->image('item.jpg'), 'image');

        $payload = $this->getJson($this->pageUrl('home'))->assertOk()->json('data.sections.0.items.0');

        $this->assertIsPublicUrl($payload['image_url'], 'section item image_url');
    }

    public function test_page_banner_url_is_an_absolute_public_url(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $page = $this->publishedPage();
        app(MediaUploadService::class)->upload($page, UploadedFile::fake()->image('banner.jpg'), 'banner');

        $bannerUrl = $this->getJson($this->pageUrl('home'))->assertOk()->json('data.banner_url');

        $this->assertIsPublicUrl($bannerUrl, 'page banner_url');
    }

    public function test_image_setting_is_published_as_a_url_not_a_storage_path(): void
    {
        Setting::factory()->create([
            'key' => 'site_logo',
            'value' => 'settings/logo.png',
            'value_type' => SettingValueType::Image,
            'group' => 'general',
            'is_public' => true,
        ]);

        $value = collect($this->getJson('/api/public/settings')->assertOk()->json('data.general'))
            ->firstWhere('key', 'site_logo')['value'] ?? null;

        $this->assertIsPublicUrl($value, 'site_logo setting value');
        $this->assertStringEndsWith('/storage/settings/logo.png', $value);
        $this->assertNotSame('settings/logo.png', $value);
    }

    public function test_empty_image_setting_is_published_as_null(): void
    {
        Setting::factory()->create([
            'key' => 'site_logo',
            'value' => '',
            'value_type' => SettingValueType::Image,
            'group' => 'general',
            'is_public' => true,
        ]);

        $row = collect($this->getJson('/api/public/settings')->assertOk()->json('data.general'))
            ->firstWhere('key', 'site_logo');

        $this->assertNotNull($row, 'site_logo should still be published');
        $value = $row['value'];

        $this->assertNull($value);
    }

    public function test_non_image_settings_are_unchanged(): void
    {
        Setting::factory()->create([
            'key' => 'site_name',
            'value' => 'Example Site',
            'value_type' => SettingValueType::String,
            'group' => 'general',
            'is_public' => true,
        ]);

        $value = collect($this->getJson('/api/public/settings')->assertOk()->json('data.general'))
            ->firstWhere('key', 'site_name')['value'] ?? null;

        $this->assertSame('Example Site', $value);
    }
}
