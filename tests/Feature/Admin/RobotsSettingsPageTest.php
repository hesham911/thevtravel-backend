<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\SettingValueType;
use App\Filament\Pages\RobotsSettingsPage;
use App\Http\Controllers\SitemapController;
use App\Models\Admin;
use App\Models\Setting;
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
}
