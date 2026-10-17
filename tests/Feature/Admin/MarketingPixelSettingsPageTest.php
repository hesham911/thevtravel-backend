<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\Marketing\MarketingPixelPlatform;
use App\Filament\Pages\MarketingPixelSettingsPage;
use App\Models\Admin;
use App\Models\MarketingPixel;
use App\Services\Marketing\MarketingPixelService;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Forms\Components\Textarea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Pixel Settings page: the three supported platforms, Meta's Conversions
 * API credentials, and the rule that a stored access token is never hydrated
 * back into the form, rendered in the page, or written to the activity log.
 */
class MarketingPixelSettingsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function pixel(MarketingPixelPlatform $platform): MarketingPixel
    {
        return MarketingPixel::query()->where('platform', $platform)->firstOrFail();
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

    private function admin(string ...$permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);

        if ($permissions !== []) {
            $role = Role::firstOrCreate(
                ['name' => 'marketing_pixels_test_'.md5(implode('|', $permissions)), 'guard_name' => 'admin'],
                ['display_name_ar' => 'اختبار', 'display_name_en' => 'Test'],
            );
            $role->syncPermissions(
                Permission::query()->where('guard_name', 'admin')->whereIn('name', $permissions)->get(),
            );
            $admin->assignRole($role);
        }

        return $admin;
    }

    // ─── Shape ───────────────────────────────────────────────────────────────

    public function test_the_page_loads_with_one_tab_per_supported_platform(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertOk()
            ->assertSee(__('admin.marketing_pixels.tabs.meta'))
            ->assertSee(__('admin.marketing_pixels.platforms.x'))
            ->assertSee(__('admin.marketing_pixels.platforms.tiktok'))
            ->assertFormFieldExists('meta.pixel_id')
            ->assertFormFieldExists('x.pixel_id')
            ->assertFormFieldExists('tiktok.pixel_id');
    }

    // ─── Saving ──────────────────────────────────────────────────────────────

    public function test_meta_settings_can_be_saved_and_the_existing_pixel_can_be_updated(): void
    {
        $this->pixel(MarketingPixelPlatform::Facebook)->update([
            'pixel_id' => '111111111111111',
            'is_public' => false,
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'meta.pixel_id' => '222222222222222',
                'meta.is_public' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $meta = $this->pixel(MarketingPixelPlatform::Facebook);

        $this->assertSame('222222222222222', $meta->pixel_id);
        $this->assertTrue($meta->is_public);
    }

    public function test_meta_pixel_id_and_enabled_toggle_remain_independent(): void
    {
        $this->pixel(MarketingPixelPlatform::Facebook)->update([
            'pixel_id' => '123456789012345',
            'is_public' => true,
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm(['meta.is_public' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $meta = $this->pixel(MarketingPixelPlatform::Facebook);

        $this->assertSame('123456789012345', $meta->pixel_id);
        $this->assertFalse($meta->is_public);
    }

    public function test_x_and_tiktok_settings_can_be_saved(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'x.pixel_id' => 'o1a2b',
                'x.is_public' => true,
                'tiktok.pixel_id' => 'C4A1B2C3D4E5F6G7H8I9',
                'tiktok.is_public' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('o1a2b', $this->pixel(MarketingPixelPlatform::X)->pixel_id);
        $this->assertTrue($this->pixel(MarketingPixelPlatform::X)->is_public);
        $this->assertSame('C4A1B2C3D4E5F6G7H8I9', $this->pixel(MarketingPixelPlatform::TikTok)->pixel_id);
        $this->assertTrue($this->pixel(MarketingPixelPlatform::TikTok)->is_public);
    }

    public function test_saving_never_creates_extra_platform_rows(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm(['meta.pixel_id' => '123456789012345'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(count(MarketingPixelPlatform::cases()), MarketingPixel::query()->count());
    }

    // ─── Validation ──────────────────────────────────────────────────────────

    public function test_pixel_validation_is_platform_specific(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'meta.pixel_id' => 'not-a-meta-pixel',
                'x.pixel_id' => str_repeat('a', 17),
                'tiktok.pixel_id' => 'too-short',
            ])
            ->call('save')
            ->assertHasFormErrors([
                'meta.pixel_id',
                'x.pixel_id',
                'tiktok.pixel_id',
            ]);
    }

    public function test_a_blank_pixel_id_is_accepted_on_every_platform(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'meta.pixel_id' => '',
                'x.pixel_id' => '',
                'tiktok.pixel_id' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($this->pixel(MarketingPixelPlatform::Facebook)->pixel_id);
    }

    // ─── Conversions API ─────────────────────────────────────────────────────

    public function test_capi_can_be_enabled_and_disabled(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'meta.meta_capi_enabled' => true,
                'meta.meta_capi_access_token' => 'enable-capi-token',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($this->pixel(MarketingPixelPlatform::Facebook)->meta_capi_enabled);

        $component
            ->fillForm(['meta.meta_capi_enabled' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse($this->pixel(MarketingPixelPlatform::Facebook)->meta_capi_enabled);
    }

    public function test_capi_requires_a_token_only_when_enabled_without_a_stored_token(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'meta.meta_capi_enabled' => true,
                'meta.meta_capi_access_token' => '',
            ])
            ->call('save')
            ->assertHasFormErrors(['meta.meta_capi_access_token' => 'required']);

        $component
            ->fillForm(['meta.meta_capi_enabled' => false])
            ->call('save')
            ->assertHasNoFormErrors();
    }

    public function test_test_mode_and_test_event_code_persist(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertFormFieldHidden('meta.meta_capi_test_event_code')
            ->fillForm([
                'meta.meta_capi_test_mode' => true,
                'meta.meta_capi_test_event_code' => 'TEST12345',
            ])
            ->assertFormFieldVisible('meta.meta_capi_test_event_code')
            ->call('save')
            ->assertHasNoFormErrors();

        $meta = $this->pixel(MarketingPixelPlatform::Facebook);

        $this->assertTrue($meta->meta_capi_test_mode);
        $this->assertSame('TEST12345', $meta->meta_capi_test_event_code);
    }

    // ─── The access token ────────────────────────────────────────────────────

    public function test_access_token_is_encrypted_hidden_and_never_hydrated_into_the_form(): void
    {
        $token = 'sensitive-meta-token-A7xP';
        $mask = str_repeat('•', 24).'A7xP';

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm(['meta.meta_capi_access_token' => $token])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormSet(['meta.meta_capi_access_token' => null])
            ->assertSee($mask)
            ->assertDontSee($token);

        $rawToken = DB::table('marketing_pixels')->where('platform', 'facebook')->value('meta_capi_access_token');
        $meta = $this->pixel(MarketingPixelPlatform::Facebook);

        $this->assertIsString($rawToken);
        $this->assertNotSame($token, $rawToken);
        $this->assertSame($token, $meta->meta_capi_access_token);
        $this->assertSame('A7xP', $meta->meta_capi_access_token_last4);
        $this->assertArrayNotHasKey('meta_capi_access_token', $meta->toArray());
        $this->assertStringNotContainsString($token, $component->html());
        $this->assertStringNotContainsString(
            $token,
            json_encode($component->get('data'), JSON_THROW_ON_ERROR),
        );
    }

    public function test_access_token_replacement_uses_a_small_textarea_without_reveal_behavior(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertFormFieldExists(
                'meta.meta_capi_access_token',
                fn (mixed $field): bool => $field instanceof Textarea
                    && $field->getRows() === 3
                    && $field->getAutocomplete() === 'new-password',
            );
    }

    public function test_current_token_indicator_does_not_decrypt_the_stored_token_to_build_the_mask(): void
    {
        DB::table('marketing_pixels')
            ->where('platform', MarketingPixelPlatform::Facebook->value)
            ->update([
                'meta_capi_access_token' => 'intentionally-not-valid-encrypted-ciphertext',
                'meta_capi_access_token_last4' => 'A7xP',
            ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertOk()
            ->assertFormSet(['meta.meta_capi_access_token' => null])
            ->assertSee(str_repeat('•', 24).'A7xP')
            ->assertDontSee('intentionally-not-valid-encrypted-ciphertext');
    }

    public function test_leaving_access_token_blank_does_not_erase_it(): void
    {
        $meta = $this->pixel(MarketingPixelPlatform::Facebook);
        $meta->update([
            'meta_capi_access_token' => 'keep-this-token-Z9qR',
            'meta_capi_access_token_last4' => 'Z9qR',
        ]);
        $rawToken = DB::table('marketing_pixels')->where('platform', 'facebook')->value('meta_capi_access_token');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'meta.meta_capi_access_token' => '',
                'meta.meta_capi_enabled' => true,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('keep-this-token-Z9qR', $meta->refresh()->meta_capi_access_token);
        $this->assertSame('Z9qR', $meta->meta_capi_access_token_last4);
        $this->assertSame(
            $rawToken,
            DB::table('marketing_pixels')->where('platform', 'facebook')->value('meta_capi_access_token'),
        );
        $this->assertTrue($meta->meta_capi_enabled);
    }

    public function test_replacing_access_token_updates_encrypted_value_and_last_four_characters(): void
    {
        $meta = $this->pixel(MarketingPixelPlatform::Facebook);
        $meta->update([
            'meta_capi_access_token' => 'old-token-1111',
            'meta_capi_access_token_last4' => '1111',
        ]);
        $oldCiphertext = DB::table('marketing_pixels')->where('platform', 'facebook')->value('meta_capi_access_token');
        $replacement = 'new-long-meta-token-K8mN';

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm(['meta.meta_capi_access_token' => $replacement])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertFormSet(['meta.meta_capi_access_token' => null])
            ->assertSee(str_repeat('•', 24).'K8mN')
            ->assertDontSee($replacement);

        $meta->refresh();
        $newCiphertext = DB::table('marketing_pixels')->where('platform', 'facebook')->value('meta_capi_access_token');

        $this->assertNotSame($oldCiphertext, $newCiphertext);
        $this->assertNotSame($replacement, $newCiphertext);
        $this->assertSame($replacement, $meta->meta_capi_access_token);
        $this->assertSame('K8mN', $meta->meta_capi_access_token_last4);
    }

    public function test_no_access_token_shows_a_clean_unconfigured_state(): void
    {
        $this->pixel(MarketingPixelPlatform::Facebook)->forceFill([
            'meta_capi_access_token' => null,
            'meta_capi_access_token_last4' => null,
        ])->save();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertFormSet(['meta.meta_capi_access_token' => null])
            ->assertSee(__('admin.marketing_pixels.states.meta_capi_access_token_not_configured'));
    }

    public function test_access_token_is_never_written_to_the_activity_log(): void
    {
        $token = 'token-that-must-not-be-logged';

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm(['meta.meta_capi_access_token' => $token])
            ->call('save')
            ->assertHasNoFormErrors();

        $activity = Activity::query()->where('description', 'marketing_pixels.updated')->latest('id')->firstOrFail();

        $this->assertStringNotContainsString($token, $activity->properties->toJson());
        $this->assertContains('meta_capi_access_token_configured', $activity->properties['changed_settings']);
    }

    public function test_capi_settings_never_reach_the_public_endpoint(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm([
                'meta.pixel_id' => '123456789012345',
                'meta.is_public' => true,
                'meta.meta_capi_enabled' => true,
                'meta.meta_capi_access_token' => 'public-endpoint-must-not-see-this',
                'meta.meta_capi_test_mode' => true,
                'meta.meta_capi_test_event_code' => 'TEST12345',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $response = $this->getJson('/api/public/marketing/pixels')->assertOk();

        $this->assertSame(['facebook' => '123456789012345'], $response->json('data'));
        $this->assertStringNotContainsString('public-endpoint-must-not-see-this', $response->getContent());
        $this->assertStringNotContainsString('TEST12345', $response->getContent());
    }

    // ─── Cache ───────────────────────────────────────────────────────────────

    public function test_saving_invalidates_the_public_cache(): void
    {
        $this->pixel(MarketingPixelPlatform::Facebook)->update([
            'pixel_id' => '111111111111111',
            'is_public' => true,
        ]);
        $this->getJson('/api/public/marketing/pixels')->assertOk();
        $this->assertTrue(Cache::has(MarketingPixelService::CACHE_KEY));

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm(['meta.pixel_id' => '222222222222222'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertFalse(Cache::has(MarketingPixelService::CACHE_KEY));
    }

    // ─── Permissions ─────────────────────────────────────────────────────────

    public function test_an_admin_with_the_pixels_view_permission_can_access_the_page(): void
    {
        Livewire::actingAs($this->admin('marketing.pixels.view'), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertOk();
    }

    public function test_admin_without_view_permission_cannot_access_the_page(): void
    {
        Livewire::actingAs($this->admin('settings.view'), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertForbidden();
    }

    public function test_view_only_admin_cannot_save(): void
    {
        Livewire::actingAs($this->admin('marketing.pixels.view'), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->assertOk()
            ->fillForm(['meta.pixel_id' => '123456789012345', 'meta.is_public' => true])
            ->call('save');

        $this->assertNull($this->pixel(MarketingPixelPlatform::Facebook)->pixel_id);
        $this->assertFalse($this->pixel(MarketingPixelPlatform::Facebook)->is_public);
    }

    public function test_an_admin_with_view_and_update_can_save(): void
    {
        Livewire::actingAs($this->admin('marketing.pixels.view', 'marketing.pixels.update'), 'admin')
            ->test(MarketingPixelSettingsPage::class)
            ->fillForm(['meta.pixel_id' => '123456789012345', 'meta.is_public' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('123456789012345', $this->pixel(MarketingPixelPlatform::Facebook)->pixel_id);
        $this->assertTrue($this->pixel(MarketingPixelPlatform::Facebook)->is_public);
    }
}
