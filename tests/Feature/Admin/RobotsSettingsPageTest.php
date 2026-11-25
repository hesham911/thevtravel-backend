<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Enums\SettingValueType;
use App\Filament\Pages\RobotsSettingsPage;
use App\Http\Controllers\SitemapController;
use App\Models\Admin;
use App\Models\Page;
use App\Models\Setting;
use App\Support\Seo\SitemapContents;
use App\Support\Seo\SitemapEntry;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The robots.txt editor.
 *
 * The point of this suite is that the screen works with nothing seeded: the
 * setting row is created on first save, and until then both the form and the
 * public file fall back to the permissive built-in default.
 */
class RobotsSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
    }

    private function admin(string ...$permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);

        if ($permissions !== []) {
            $role = Role::firstOrCreate(
                ['name' => 'robots_test_'.md5(implode('|', $permissions)), 'guard_name' => 'admin'],
                ['display_name_ar' => 'اختبار', 'display_name_en' => 'Test'],
            );
            $role->syncPermissions(
                Permission::query()->where('guard_name', 'admin')->whereIn('name', $permissions)->get(),
            );
            $admin->assignRole($role);
        }

        return $admin;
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

    // ── Access ────────────────────────────────────────────────────────────

    public function test_super_admin_can_open_the_page(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(RobotsSettingsPage::class)
            ->assertOk();
    }

    public function test_content_view_permission_is_enough_to_open_the_page(): void
    {
        Livewire::actingAs($this->admin('content.view'), 'admin')
            ->test(RobotsSettingsPage::class)
            ->assertOk();
    }

    public function test_an_admin_without_content_view_cannot_access_the_page(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $this->assertFalse(RobotsSettingsPage::canAccess());
    }

    // ── Defaults without any seeded row ───────────────────────────────────

    public function test_the_form_opens_on_the_built_in_default_with_nothing_stored(): void
    {
        $this->assertDatabaseMissing('settings', ['key' => SitemapController::ROBOTS_SETTING_KEY]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(RobotsSettingsPage::class)
            ->assertSet('data.robots_body', SitemapController::DEFAULT_ROBOTS_BODY);
    }

    public function test_the_default_does_not_block_crawlers(): void
    {
        $page = new RobotsSettingsPage;

        $this->assertFalse($page->blocksAllCrawlers(SitemapController::DEFAULT_ROBOTS_BODY));
    }

    // ── Saving ────────────────────────────────────────────────────────────

    public function test_saving_creates_the_setting_row_on_first_use(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(RobotsSettingsPage::class)
            ->set('data.robots_body', "User-agent: *\nDisallow: /admin")
            ->call('save');

        $this->assertDatabaseHas('settings', [
            'key' => SitemapController::ROBOTS_SETTING_KEY,
            'value' => "User-agent: *\nDisallow: /admin",
            'group' => 'seo',
            'is_public' => false,
        ]);
    }

    public function test_the_saved_body_is_what_the_public_file_serves(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(RobotsSettingsPage::class)
            ->set('data.robots_body', "User-agent: *\nDisallow: /private")
            ->call('save');

        $this->get('/robots.txt')
            ->assertOk()
            ->assertSee('Disallow: /private');
    }

    public function test_blocking_every_crawler_needs_an_explicit_confirmation(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(RobotsSettingsPage::class)
            ->set('data.robots_body', "User-agent: *\nDisallow: /")
            ->call('save');

        $this->assertDatabaseMissing('settings', ['key' => SitemapController::ROBOTS_SETTING_KEY]);
    }

    public function test_blocking_every_crawler_is_allowed_once_confirmed(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(RobotsSettingsPage::class)
            ->set('data.robots_body', "User-agent: *\nDisallow: /")
            ->set('data.confirm_disallow_all', true)
            ->call('save');

        $this->assertDatabaseHas('settings', ['key' => SitemapController::ROBOTS_SETTING_KEY]);
    }

    public function test_an_admin_without_content_update_cannot_save(): void
    {
        Livewire::actingAs($this->admin('content.view'), 'admin')
            ->test(RobotsSettingsPage::class)
            ->set('data.robots_body', "User-agent: *\nDisallow: /admin")
            ->call('save');

        $this->assertDatabaseMissing('settings', ['key' => SitemapController::ROBOTS_SETTING_KEY]);
    }

    // ── Preview ───────────────────────────────────────────────────────────

    public function test_the_preview_matches_what_is_served_including_the_sitemap_line(): void
    {
        $preview = (new RobotsSettingsPage)->fullRobotsTxt(SitemapController::DEFAULT_ROBOTS_BODY);

        $this->assertStringContainsString('Sitemap: '.SitemapController::sitemapUrl(), $preview);
        $this->assertStringContainsString(SitemapController::DEFAULT_ROBOTS_BODY, $preview);
    }

    public function test_the_setting_row_is_not_exposed_through_the_public_settings_endpoint(): void
    {
        Setting::query()->create([
            'key' => SitemapController::ROBOTS_SETTING_KEY,
            'value' => "User-agent: *\nDisallow: /private",
            'value_type' => SettingValueType::Text,
            'group' => 'seo',
            'is_public' => false,
        ]);

        $this->getJson('/api/public/settings')
            ->assertOk()
            ->assertDontSee(SitemapController::ROBOTS_SETTING_KEY);
    }

    // ── Sitemap panel ─────────────────────────────────────────────────────

    /**
     * The panel reports on the very object the public endpoint renders, so
     * what an administrator is shown and what a crawler is served cannot
     * drift apart.
     */
    public function test_the_sitemap_report_describes_what_the_public_sitemap_lists(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'is_indexable' => true,
            'include_in_sitemap' => true,
            'public_path' => ['en' => '/about', 'fr' => '/a-propos'],
        ]);

        $report = (new RobotsSettingsPage)->sitemapReport();

        $this->assertSame(SitemapController::sitemapUrl(), $report['url']);
        // One URL per page, so one entry and no per-language breakdown. The
        // panel says so in words rather than showing an empty breakdown that
        // would read as five missing languages.
        $this->assertSame(1, $report['contents']->count());
        $this->assertSame(1, $report['counts'][SitemapEntry::SOURCE_PAGE]);
        $this->assertTrue($report['localized_urls']);
        $this->assertSame(['en' => 1], array_filter($report['locales']));
        $this->assertSame(6, $report['language_count']);
        $this->assertSame([], $report['contents']->errors);
    }

    public function test_the_report_breaks_down_by_language_once_urls_are_localized(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        config(['seo.localized_urls' => true]);

        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'is_indexable' => true,
            'include_in_sitemap' => true,
            'public_path' => ['en' => '/en/about', 'fr' => '/fr/a-propos'],
        ]);

        $report = (new RobotsSettingsPage)->sitemapReport();

        $this->assertTrue($report['localized_urls']);
        $this->assertSame(['en' => 1], array_filter($report['locales']));
    }

    /**
     * Built rather than read from the cache: an administrator opening the
     * screen is asking what the sitemap holds now, including a page they
     * published a minute ago behind a still-warm cache.
     */
    public function test_the_report_reflects_content_published_behind_a_warm_cache(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        SitemapContents::cached();

        Page::factory()->create([
            'key' => 'faq',
            'status' => ContentStatus::Published,
            'is_indexable' => true,
            'include_in_sitemap' => true,
            'public_path' => ['en' => '/faq'],
        ]);

        $report = (new RobotsSettingsPage)->sitemapReport();

        $this->assertSame(1, $report['contents']->count());
        $this->assertTrue($report['is_cached']);
    }

    public function test_refreshing_the_sitemap_rebuilds_the_cached_report(): void
    {
        SitemapContents::cached();
        $this->assertTrue(SitemapContents::isCached());

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(RobotsSettingsPage::class)
            ->call('refreshSitemap');

        $this->assertTrue(SitemapContents::isCached());
        $this->assertSame(0, SitemapContents::cached()->count());
    }

    public function test_an_admin_without_content_update_cannot_refresh_the_sitemap(): void
    {
        SitemapContents::cached();

        Livewire::actingAs($this->admin('content.view'), 'admin')
            ->test(RobotsSettingsPage::class)
            ->call('refreshSitemap');

        $this->assertTrue(SitemapContents::isCached());
    }

    /**
     * The panel is rendered by the page's own Blade view, so this is also
     * what catches a broken template — the Livewire test above renders the
     * component, not the page body.
     */
    public function test_the_page_body_renders_the_sitemap_panel(): void
    {
        Page::factory()->create([
            'key' => 'about-us',
            'status' => ContentStatus::Published,
            'is_indexable' => true,
            'include_in_sitemap' => true,
            'public_path' => ['en' => '/about'],
        ]);

        $this->actingAs($this->superAdmin(), 'admin')
            ->get(RobotsSettingsPage::getUrl())
            ->assertOk()
            ->assertSee(SitemapController::sitemapUrl())
            ->assertSee(__('admin.cms.sitemap_panel_title'));
    }
}
