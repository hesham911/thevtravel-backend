<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Pages\WebsiteContentPageSettingsPage;
use App\Models\Admin;
use App\Models\Page;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Per-page SEO administration.
 *
 * The page inventory is the content definition registry, so this suite also
 * guards that no second hardcoded list of page keys crept back in.
 */
class WebsiteContentPageSettingsPageTest extends TestCase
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
                ['name' => 'page_seo_test_'.md5(implode('|', $permissions)), 'guard_name' => 'admin'],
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
        Page::factory()->create(['key' => 'home']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->assertOk();
    }

    public function test_content_view_permission_is_enough_to_open_the_page(): void
    {
        Page::factory()->create(['key' => 'home']);

        Livewire::actingAs($this->admin('content.view'), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->assertOk();
    }

    public function test_an_admin_without_content_view_cannot_access_the_page(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $this->assertFalse(WebsiteContentPageSettingsPage::canAccess());
    }

    // ── Inventory comes from the registry ─────────────────────────────────

    public function test_every_defined_page_has_a_settings_screen(): void
    {
        $admin = $this->superAdmin();

        foreach (app(ContentDefinitionRegistry::class)->allPages() as $definition) {
            Page::factory()->create(['key' => $definition->key]);

            Livewire::actingAs($admin, 'admin')
                ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => $definition->key])
                ->assertOk();
        }
    }

    public function test_a_page_key_the_registry_does_not_declare_returns_404(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'not-a-defined-page'])
            ->assertNotFound();
    }

    /** A defined page whose row was never seeded must still open, on defaults. */
    public function test_the_form_opens_on_safe_defaults_when_the_page_row_is_missing(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->assertOk();

        $component->assertSet('data.is_indexable', true)
            ->assertSet('data.include_in_sitemap', true)
            ->assertSet('data.canonical_url', '');
    }

    // ── Saving ────────────────────────────────────────────────────────────

    public function test_saving_writes_localized_seo_and_only_the_shared_public_path(): void
    {
        // This exercises a public path per language, which the site does not
        // use: it serves one URL per page (config `seo.localized_urls`), and
        // the form then renders a single path field. The capability stays
        // covered so moving to locale-prefixed URLs is a configuration change
        // against tested behaviour.
        config(['seo.localized_urls' => true]);

        $page = Page::factory()->create(['key' => 'home']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->set('data.meta_title.en', 'Home')
            ->set('data.meta_title.ar', 'الرئيسية')
            ->set('data.meta_description.en', 'Landing page')
            ->set('data.meta_description.ar', 'الصفحة الأولى')
            ->set('data.public_path.en', '/en')
            ->set('data.public_path.ar', '/ar')
            ->set('data.canonical_url', 'https://example.test/home')
            ->set('data.is_indexable', false)
            ->set('data.include_in_sitemap', false)
            ->call('save')
            ->assertHasNoErrors();

        $page->refresh();

        $this->assertSame('Home', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('الرئيسية', $page->getTranslation('meta_title', 'ar'));
        $this->assertSame('الصفحة الأولى', $page->getTranslation('meta_description', 'ar'));
        $this->assertSame('/en', $page->getTranslation('public_path', 'en'));
        $this->assertArrayNotHasKey('ar', $page->getTranslations('public_path'));
        $this->assertSame('https://example.test/home', $page->canonical_url);
        $this->assertFalse($page->is_indexable);
        $this->assertFalse($page->include_in_sitemap);
    }

    public function test_saving_stamps_the_editing_admin(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        $admin = $this->superAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->set('data.public_path.en', '/en')
            ->call('save');

        $this->assertSame($admin->id, $page->refresh()->updated_by_admin_id);
    }

    public function test_clearing_the_shared_path_preserves_unedited_legacy_paths(): void
    {
        // This exercises a public path per language, which the site does not
        // use: it serves one URL per page (config `seo.localized_urls`), and
        // the form then renders a single path field. The capability stays
        // covered so moving to locale-prefixed URLs is a configuration change
        // against tested behaviour.
        config(['seo.localized_urls' => true]);

        $page = Page::factory()->create([
            'key' => 'home',
            'public_path' => ['en' => '/en', 'ar' => '/ar'],
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->set('data.public_path.en', '')
            ->set('data.public_path.ar', '')
            ->call('save')
            ->assertHasNoErrors();

        // Not an empty JSON object: scopeSitemapEligible() reads a non-null
        // column as "this page has somewhere to point at".
        $this->assertSame(['ar' => '/ar'], $page->refresh()->getTranslations('public_path'));
        $this->assertNull($page->resolvedPublicUrl());
    }

    public function test_a_malformed_public_path_is_rejected(): void
    {
        Page::factory()->create(['key' => 'home']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->set('data.public_path.en', 'en/no-leading-slash')
            ->call('save')
            ->assertHasErrors('data.public_path.en');
    }

    public function test_two_pages_cannot_claim_the_same_public_path(): void
    {
        Page::factory()->create(['key' => 'home', 'public_path' => ['en' => '/en/shared']]);
        Page::factory()->create(['key' => 'about-us']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'about-us'])
            ->set('data.public_path.en', '/en/shared')
            ->call('save')
            ->assertHasErrors('data.public_path.en');
    }

    public function test_a_page_may_keep_its_own_path_on_re_save(): void
    {
        Page::factory()->create(['key' => 'home', 'public_path' => ['en' => '/en']]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->call('save')
            ->assertHasNoErrors();
    }

    public function test_an_admin_without_content_update_cannot_save(): void
    {
        $page = Page::factory()->create(['key' => 'home', 'public_path' => ['en' => '/en']]);

        Livewire::actingAs($this->admin('content.view'), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->set('data.public_path.en', '/en/changed')
            ->call('save');

        $this->assertSame('/en', $page->refresh()->getTranslation('public_path', 'en'));
    }

    public function test_saving_does_not_disturb_the_published_at_stamp(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        $publishedAt = $page->fresh()->published_at;

        $this->travel(1)->days();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'home'])
            ->set('data.public_path.en', '/en')
            ->call('save');

        $this->assertTrue($publishedAt->equalTo($page->refresh()->published_at));
    }
}
