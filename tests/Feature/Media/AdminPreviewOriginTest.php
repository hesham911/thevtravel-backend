<?php

namespace Tests\Feature\Media;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Enums\SettingValueType;
use App\Filament\Pages\SettingsPage;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Setting;
use App\Services\Media\MediaUploadService;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Forms\Components\FileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The admin panel and the public API are served from DIFFERENT hosts:
 *
 *   admin  -> http://admin.<app host>   (config app.admin_domain)
 *   public -> http://<app host>         (config app.url)
 *
 * Filament's upload widget fetches a file's preview with a real XHR, so a
 * preview URL pointing at the public host is a cross-origin request and the
 * browser blocks it — the reported symptom was an image preview failing with a
 * CORS error in the admin panel.
 *
 * The fix is NOT to relax CORS and NOT to make the public API relative. Media
 * is published under two logical disks that share one directory: the panel gets
 * a host-relative URL (same-origin, no CORS involved at all) and the API keeps
 * emitting an absolute URL for the separately hosted frontend.
 *
 * These tests pin both halves of that, plus the invariants that make it safe.
 */
class AdminPreviewOriginTest extends TestCase
{
    use RefreshDatabase;

    private string $adminOrigin;

    private string $publicOrigin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publicOrigin = rtrim((string) config('app.url'), '/');
        $this->adminOrigin = 'http://'.(config('app.admin_domain')
            ?: 'admin.'.parse_url($this->publicOrigin, PHP_URL_HOST));

        $this->seed(RolesPermissionsSeeder::class);

        config()->set('app.url', $this->publicOrigin);
        config()->set('filesystems.disks.public.url', $this->publicOrigin.'/storage');
        config()->set('filesystems.disks.filament_public.url', '/storage');

        Storage::forgetDisk('public');
        Storage::forgetDisk('filament_public');

        Storage::fake('public');
        Storage::fake('filament_public');
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    // ─── The two disks are one physical location ─────────────────────────────

    /**
     * If the roots ever diverged, the same file would exist in two places and
     * every guarantee below would silently become false for half the media.
     */
    public function test_both_public_disks_resolve_to_the_same_directory(): void
    {
        $this->assertSame(
            config('filesystems.disks.public.root'),
            config('filesystems.disks.filament_public.root'),
        );
    }

    public function test_the_admin_preview_disk_url_is_host_relative(): void
    {
        $url = config('filesystems.disks.filament_public.url');

        $this->assertStringStartsWith('/', $url);
        $this->assertStringNotContainsString('://', $url);
    }

    public function test_the_public_disk_url_stays_absolute(): void
    {
        $this->assertStringContainsString('://', (string) config('filesystems.disks.public.url'));
    }

    // ─── Filament previews never cross to the public host ────────────────────

    public function test_a_settings_image_preview_url_is_same_origin_for_the_admin_panel(): void
    {
        $setting = Setting::factory()->create([
            'key' => 'site_logo',
            'group' => 'general',
            'is_public' => true,
            'value' => 'settings/existing-logo.webp',
            'value_type' => SettingValueType::Image,
        ]);

        Storage::disk('filament_public')->put($setting->value, 'existing image');

        $page = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class);

        // `site_logo` is a bilingual image setting, so it renders one upload
        // per locale under the setting's state path. Both have to stay
        // same-origin, not just the English one.
        foreach (['en', 'ar'] as $locale) {
            $page->assertFormFieldExists(
                "setting_{$setting->id}.{$locale}",
                'form',
                function (FileUpload $field) use ($setting, $locale): bool {
                    $this->assertSame('filament_public', $field->getDiskName(), "The {$locale} upload is on the wrong disk.");

                    $url = $field->getUploadedFile($setting->value, null)['url'];

                    $this->assertSame('/storage/settings/existing-logo.webp', $url);
                    $this->assertStringNotContainsString($this->publicOrigin, $url);

                    return true;
                },
            );
        }
    }

    /**
     * Spatie-backed uploads resolve their preview from the MEDIA ROW's disk,
     * not from the form field, so the collections themselves have to be on the
     * admin preview disk or the panel goes cross-origin again.
     */
    public function test_page_section_media_previews_same_origin_in_the_admin_panel(): void
    {
        $section = PageSection::factory()->create();

        $media = app(MediaUploadService::class)
            ->upload($section, UploadedFile::fake()->image('bg.jpg'), 'background');

        $this->assertSame('filament_public', $media->disk);
        $this->assertStringNotContainsString('://', $media->getUrl());
        $this->assertStringNotContainsString($this->publicOrigin, $media->getUrl());
    }

    public function test_every_core_media_collection_uses_the_admin_preview_disk(): void
    {
        $section = PageSection::factory()->create();

        foreach (['background', 'image', 'icon', 'gallery', 'video'] as $collection) {
            $media = app(MediaUploadService::class)
                ->upload($section, UploadedFile::fake()->image("{$collection}.jpg"), $collection);

            $this->assertSame('filament_public', $media->disk, "Collection {$collection} is on the wrong disk.");
        }
    }

    // ─── The public API still emits absolute URLs ────────────────────────────

    public function test_the_public_api_returns_an_absolute_media_url_on_the_public_host(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
        ]);

        app(MediaUploadService::class)
            ->upload($section, UploadedFile::fake()->image('bg.jpg'), 'background');

        $url = $this->getJson('/api/public/pages/home/sections')
            ->assertOk()
            ->json('data.sections.0.media.background.url');

        $this->assertIsString($url);
        $this->assertStringStartsWith($this->publicOrigin.'/storage/', $url);
    }

    /**
     * The API must be absolute against APP_URL, not against whatever host the
     * request happened to arrive on — otherwise a response rendered while the
     * admin host is active would hand the frontend admin-origin URLs.
     */
    public function test_the_public_api_media_url_never_carries_the_admin_origin(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
        ]);

        app(MediaUploadService::class)
            ->upload($section, UploadedFile::fake()->image('bg.jpg'), 'background');

        $url = $this->withHeader('Host', parse_url($this->adminOrigin, PHP_URL_HOST))
            ->getJson('/api/public/pages/home/sections')
            ->assertOk()
            ->json('data.sections.0.media.background.url');

        $this->assertStringStartsWith($this->publicOrigin.'/storage/', $url);
        $this->assertStringNotContainsString($this->adminOrigin, $url);
    }

    /**
     * Media written before the admin preview disk existed still names `public`
     * and still resolves absolutely — nothing had to be rewritten in the
     * database for the API contract to keep holding.
     */
    public function test_media_still_on_the_legacy_public_disk_is_served_absolutely(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'status' => ContentStatus::Published]);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'status' => ContentStatus::Published,
        ]);

        $media = app(MediaUploadService::class)
            ->upload($section, UploadedFile::fake()->image('bg.jpg'), 'background');

        // Simulate a row created before the disk default changed.
        $media->forceFill(['disk' => 'public'])->save();
        Storage::disk('public')->put($media->id.'/'.$media->file_name, 'legacy bytes');

        $url = $this->getJson('/api/public/pages/home/sections')
            ->assertOk()
            ->json('data.sections.0.media.background.url');

        $this->assertStringStartsWith($this->publicOrigin.'/storage/', $url);
    }

    // ─── No broad CORS relaxation was introduced ─────────────────────────────

    /**
     * The panel is same-origin now, so the fix needed no CORS change at all —
     * no published config/cors.php, and therefore no origin list widened and
     * no header relaxed on this application's behalf.
     */
    public function test_the_fix_introduced_no_cors_configuration_override(): void
    {
        $this->assertFileDoesNotExist(config_path('cors.php'));
    }

    /**
     * Serving `storage/*` through the CORS middleware was the alternative fix
     * and is deliberately not taken: the admin preview is same-origin, so no
     * cross-origin storage response has to be permitted at all.
     */
    public function test_storage_is_not_exposed_through_the_cors_middleware(): void
    {
        $this->assertNotContains('storage/*', (array) config('cors.paths', []));
    }
}
