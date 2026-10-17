<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Pages\AnalyticsSettingsPage;
use App\Models\Admin;
use App\Models\GoogleAnalyticsSetting;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Google Analytics settings page: who may see it, who may change it, and
 * what a change leaves behind in the audit trail.
 *
 * Access is gated on `settings.integrations.*` specifically — the broader
 * `settings.*` pair that the Site Settings page uses must not reach these
 * credentials.
 */
class AnalyticsSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function admin(string ...$permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);

        if ($permissions !== []) {
            $role = Role::firstOrCreate(
                ['name' => 'analytics_settings_test_'.md5(implode('|', $permissions)), 'guard_name' => 'admin'],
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

    // ─── Access ──────────────────────────────────────────────────────────────

    public function test_super_admin_can_access_the_page(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertOk();
    }

    public function test_an_admin_with_the_integrations_view_permission_can_access_the_page(): void
    {
        Livewire::actingAs($this->admin('settings.integrations.view'), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertOk();
    }

    public function test_an_admin_without_integrations_view_cannot_access_the_page(): void
    {
        Livewire::actingAs($this->admin('settings.view', 'settings.update'), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertForbidden();
    }

    public function test_the_site_settings_permissions_do_not_grant_integrations_access(): void
    {
        $this->actingAs($this->admin('settings.view', 'settings.update'), 'admin');

        $this->assertFalse(AnalyticsSettingsPage::canAccess());
    }

    public function test_a_content_manager_cannot_access_the_page(): void
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('content_manager');

        Livewire::actingAs($admin, 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertForbidden();
    }

    // ─── Saving ──────────────────────────────────────────────────────────────

    public function test_saving_persists_all_fields(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm([
                'enabled' => true,
                'measurement_id' => 'G-ABC123',
                'api_secret' => 'shh-secret',
                'property_id' => '123456789',
                'service_account_json' => '{"type":"service_account"}',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $setting = GoogleAnalyticsSetting::current();

        $this->assertTrue($setting->enabled);
        $this->assertSame('G-ABC123', $setting->measurement_id);
        $this->assertSame('shh-secret', $setting->api_secret);
        $this->assertSame('123456789', $setting->property_id);
        $this->assertSame('{"type":"service_account"}', $setting->service_account_json);
    }

    public function test_saving_updates_the_single_row_rather_than_creating_another(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['measurement_id' => 'G-ABC123'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1, GoogleAnalyticsSetting::query()->count());
    }

    // ─── Validation ──────────────────────────────────────────────────────────

    public function test_measurement_id_must_match_the_expected_format(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['measurement_id' => 'not-a-measurement-id'])
            ->call('save')
            ->assertHasFormErrors(['measurement_id' => 'regex']);
    }

    public function test_property_id_must_be_numeric(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['property_id' => 'not-numeric'])
            ->call('save')
            ->assertHasFormErrors(['property_id' => 'regex']);
    }

    public function test_service_account_json_must_be_valid_json(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['service_account_json' => 'not json at all'])
            ->call('save')
            ->assertHasFormErrors(['service_account_json' => 'json']);
    }

    public function test_every_field_may_be_left_blank(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm([
                'measurement_id' => null,
                'property_id' => null,
                'service_account_json' => null,
            ])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_stored_values_are_shown_on_reload(): void
    {
        GoogleAnalyticsSetting::current()->update(['measurement_id' => 'G-EXISTING']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertFormSet(['measurement_id' => 'G-EXISTING']);
    }

    // ─── Permission model on the save path ───────────────────────────────────

    public function test_a_view_only_admin_cannot_save(): void
    {
        Livewire::actingAs($this->admin('settings.integrations.view'), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertOk()
            ->fillForm(['measurement_id' => 'G-SHOULDNOTSAVE'])
            ->call('save');

        $this->assertNull(GoogleAnalyticsSetting::current()->measurement_id);
    }

    public function test_a_view_only_admin_writes_no_activity_entry(): void
    {
        Livewire::actingAs($this->admin('settings.integrations.view'), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['measurement_id' => 'G-SHOULDNOTSAVE'])
            ->call('save');

        $this->assertSame(0, Activity::query()->where('description', 'analytics_settings.updated')->count());
    }

    public function test_an_admin_with_view_and_update_can_save(): void
    {
        Livewire::actingAs(
            $this->admin('settings.integrations.view', 'settings.integrations.update'),
            'admin',
        )
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['measurement_id' => 'G-ALLOWED'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('G-ALLOWED', GoogleAnalyticsSetting::current()->measurement_id);
    }

    // ─── Audit trail ─────────────────────────────────────────────────────────

    public function test_a_change_is_recorded_in_the_activity_log(): void
    {
        GoogleAnalyticsSetting::current()->update(['measurement_id' => 'G-OLD']);

        $admin = $this->superAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['measurement_id' => 'G-NEW'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'settings',
            'description' => 'analytics_settings.updated',
            'causer_type' => $admin->getMorphClass(),
            'causer_id' => $admin->id,
        ]);

        $activity = Activity::query()
            ->where('description', 'analytics_settings.updated')
            ->where('properties->key', 'measurement_id')
            ->firstOrFail();

        $this->assertSame('G-OLD', $activity->properties['old_value']);
        $this->assertSame('G-NEW', $activity->properties['new_value']);
    }

    public function test_saving_an_unchanged_value_logs_nothing_for_that_key(): void
    {
        GoogleAnalyticsSetting::current()->update(['measurement_id' => 'G-SAME']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['measurement_id' => 'G-SAME'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(0, Activity::query()
            ->where('description', 'analytics_settings.updated')
            ->where('properties->key', 'measurement_id')
            ->count());
    }

    // ─── Stored credentials are write-only in the panel ──────────────────────

    /**
     * A field pre-filled with its stored value ships that value to the browser
     * inside the Livewire payload; `->password()` only hides it visually. So a
     * stored credential is never hydrated back into the form at all.
     */
    public function test_a_stored_secret_is_never_hydrated_back_into_the_form(): void
    {
        GoogleAnalyticsSetting::current()->update([
            'measurement_id' => 'G-EXISTING',
            'api_secret' => 'stored-api-secret',
            'service_account_json' => '{"private_key":"stored-private-key"}',
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertFormSet([
                'measurement_id' => 'G-EXISTING',
                'api_secret' => null,
                'service_account_json' => null,
            ])
            ->assertDontSee('stored-api-secret')
            ->assertDontSee('stored-private-key');
    }

    /** The page still reports whether a credential is installed, masked. */
    public function test_the_page_reports_a_stored_secret_only_as_a_masked_indicator(): void
    {
        GoogleAnalyticsSetting::current()->update(['api_secret' => 'abcdefWXYZ']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->assertSee('WXYZ')
            ->assertDontSee('abcdefWXYZ');
    }

    /**
     * The secret fields start empty on every load, so saving any other field
     * must not be read as "clear the credential".
     */
    public function test_saving_with_the_secret_fields_left_blank_keeps_the_stored_credentials(): void
    {
        GoogleAnalyticsSetting::current()->update([
            'api_secret' => 'stored-api-secret',
            'service_account_json' => '{"private_key":"stored-private-key"}',
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['measurement_id' => 'G-CHANGED'])
            ->call('save')
            ->assertHasNoFormErrors();

        $setting = GoogleAnalyticsSetting::current()->refresh();

        $this->assertSame('G-CHANGED', $setting->measurement_id);
        $this->assertSame('stored-api-secret', $setting->api_secret);
        $this->assertSame('{"private_key":"stored-private-key"}', $setting->service_account_json);
    }

    public function test_a_supplied_secret_still_replaces_the_stored_one(): void
    {
        GoogleAnalyticsSetting::current()->update(['api_secret' => 'old-api-secret']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm(['api_secret' => 'new-api-secret'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('new-api-secret', GoogleAnalyticsSetting::current()->refresh()->api_secret);
    }

    /**
     * The activity log is long-lived, broadly readable and exportable. It
     * records THAT a credential changed, never the credential.
     */
    public function test_the_activity_log_never_records_a_raw_credential(): void
    {
        GoogleAnalyticsSetting::current()->update(['api_secret' => 'old-api-secret']);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm([
                'api_secret' => 'new-api-secret',
                'service_account_json' => '{"private_key":"new-private-key"}',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $properties = Activity::query()->pluck('properties')->map(fn ($p) => json_encode($p))->implode(' ');

        $this->assertStringNotContainsString('old-api-secret', $properties);
        $this->assertStringNotContainsString('new-api-secret', $properties);
        $this->assertStringNotContainsString('new-private-key', $properties);

        $this->assertDatabaseHas('activity_log', ['description' => 'analytics_settings.secret_updated']);
    }

    // ─── Secrets stay off the public endpoint ────────────────────────────────

    public function test_credentials_saved_here_never_reach_the_public_endpoint(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(AnalyticsSettingsPage::class)
            ->fillForm([
                'enabled' => true,
                'measurement_id' => 'G-ABC123',
                'api_secret' => 'admin-entered-secret',
                'property_id' => '987654321',
                'service_account_json' => '{"private_key":"admin-entered-key"}',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $content = $this->getJson('/api/public/marketing/analytics')->assertOk()->getContent();

        $this->assertStringContainsString('G-ABC123', $content);
        $this->assertStringNotContainsString('admin-entered-secret', $content);
        $this->assertStringNotContainsString('987654321', $content);
        $this->assertStringNotContainsString('admin-entered-key', $content);
    }

    // ─── Translations ────────────────────────────────────────────────────────

    public function test_every_field_has_a_translated_label_and_helper_in_both_locales(): void
    {
        $keys = ['ga_enabled', 'ga_measurement_id', 'ga_api_secret', 'ga_property_id', 'ga_service_account_json'];

        foreach ($keys as $key) {
            foreach (['en', 'ar'] as $locale) {
                foreach (['label', 'helper'] as $part) {
                    $translationKey = "admin.analytics_settings.fields.{$key}.{$part}";

                    $this->assertNotSame(
                        $translationKey,
                        __($translationKey, locale: $locale),
                        "Missing {$locale} {$part} for {$key}.",
                    );
                }
            }
        }
    }
}
