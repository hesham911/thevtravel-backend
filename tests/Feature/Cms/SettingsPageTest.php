<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\SettingValueType;
use App\Filament\Pages\SettingsPage;
use App\Models\Admin;
use App\Models\Page;
use App\Models\Setting;
use Database\Seeders\CmsSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Save-path behaviour of the Site Settings page: a save must only touch rows
 * that actually changed, and every real change must leave an activity entry.
 */
class SettingsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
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

    private function stringSetting(string $key, string $value): Setting
    {
        return Setting::factory()->create([
            'key' => $key,
            'value' => $value,
            'value_type' => SettingValueType::String,
            'group' => 'general',
            'is_public' => true,
        ]);
    }

    // ─── No-op saves ─────────────────────────────────────────────────────────

    public function test_saving_without_changing_anything_does_not_touch_the_row(): void
    {
        $setting = $this->stringSetting('site_name', 'Example Site');
        $originalUpdatedAt = $setting->updated_at;

        // Move the clock so any write would produce a visibly different
        // updated_at rather than colliding with the original timestamp.
        $this->travel(5)->minutes();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save');

        $fresh = $setting->fresh();

        $this->assertSame('Example Site', $fresh->value);
        $this->assertEquals($originalUpdatedAt->timestamp, $fresh->updated_at->timestamp);
    }

    public function test_unchanged_setting_writes_no_activity_entry(): void
    {
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save');

        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_only_the_changed_setting_is_written(): void
    {
        $changed = $this->stringSetting('site_name', 'Example Site');
        $untouched = $this->stringSetting('contact_map_url', 'Stays the same');
        $untouchedUpdatedAt = $untouched->updated_at;

        $this->travel(5)->minutes();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->set("data.setting_{$changed->id}", 'Example Site Renamed')
            ->call('save');

        $this->assertSame('Example Site Renamed', $changed->fresh()->value);
        $this->assertEquals($untouchedUpdatedAt->timestamp, $untouched->fresh()->updated_at->timestamp);
    }

    // ─── Activity logging ────────────────────────────────────────────────────

    public function test_real_change_is_recorded_in_the_activity_log(): void
    {
        $setting = $this->stringSetting('site_name', 'Example Site');
        $admin = $this->superAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(SettingsPage::class)
            ->set("data.setting_{$setting->id}", 'Example Site Renamed')
            ->call('save');

        $this->assertDatabaseCount('activity_log', 1);

        $activity = Activity::query()->latest('id')->first();

        $this->assertNotNull($activity);
        $this->assertSame('settings', $activity->log_name);
        $this->assertSame('website_settings.updated', $activity->description);
        $this->assertSame('site_name', $activity->properties['key']);
        $this->assertSame('Example Site', $activity->properties['old_value']);
        $this->assertSame('Example Site Renamed', $activity->properties['new_value']);
        $this->assertSame($admin->getKey(), $activity->causer_id);
    }

    public function test_two_changed_settings_produce_two_entries(): void
    {
        $a = $this->stringSetting('site_name', 'One');
        $b = $this->stringSetting('contact_map_url', 'Two');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->set("data.setting_{$a->id}", 'One changed')
            ->set("data.setting_{$b->id}", 'Two changed')
            ->call('save');

        $this->assertDatabaseCount('activity_log', 2);
    }

    /** Only the three generic keys — no project-specific extras alongside them. */
    public function test_activity_properties_carry_no_project_specific_keys(): void
    {
        $setting = $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->set("data.setting_{$setting->id}", 'Example Site Renamed')
            ->call('save');

        $properties = Activity::query()->latest('id')->first()->properties->all();

        $keys = array_keys($properties);
        sort($keys);

        $this->assertSame(['key', 'new_value', 'old_value'], $keys);
    }

    // ─── Image field ─────────────────────────────────────────────────────────

    public function test_settings_page_renders_with_an_image_setting_present(): void
    {
        Setting::factory()->create([
            'key' => 'site_logo',
            'value' => '',
            'value_type' => SettingValueType::Image,
            'group' => 'general',
            'is_public' => true,
        ]);
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk();
    }

    /** Image inputs are sorted to the front of their group's schema. */
    public function test_image_settings_are_rendered_before_text_settings_in_their_group(): void
    {
        // Keys chosen so alphabetical order would put the image LAST — the
        // ordering under test must override that.
        $this->stringSetting('a_first_text', 'text');
        $image = Setting::factory()->create([
            'key' => 'z_last_image',
            'value' => '',
            'value_type' => SettingValueType::Image,
            'group' => 'general',
            'is_public' => true,
        ]);

        $text = Setting::query()->where('key', 'a_first_text')->firstOrFail();

        $html = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->html();

        // The `data.` prefix is the field's own wire:model path, so it matches
        // the rendered input and not the Livewire state snapshot at the top of
        // the document (which is in mount()/alphabetical order).
        $imagePosition = strpos($html, "data.setting_{$image->id}");
        $textPosition = strpos($html, "data.setting_{$text->id}");

        $this->assertNotFalse($imagePosition, 'image field should be rendered');
        $this->assertNotFalse($textPosition, 'text field should be rendered');
        $this->assertLessThan(
            $textPosition,
            $imagePosition,
            'the image upload should render before the text input in its group',
        );
    }

    // ─── Code-defined settings (secondary_logo) ──────────────────────────────

    /** The inputs exist in code, so they render before any row carries the key. */
    public function test_secondary_logo_inputs_render_without_a_database_row(): void
    {
        $this->stringSetting('site_name', 'Example Site');

        $this->assertDatabaseMissing('settings', ['key' => 'secondary_logo']);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertSee('data.setting_secondary_logo.en', escape: false)
            ->assertSee('data.setting_secondary_logo.ar', escape: false)
            ->assertFormSet([
                'setting_secondary_logo.en' => null,
                'setting_secondary_logo.ar' => null,
            ]);

        $general = $component->instance()->getGroupedSettings()['general'];

        $this->assertTrue($general->contains('key', 'secondary_logo'));
    }

    public function test_saving_without_a_secondary_logo_does_not_insert_an_empty_row(): void
    {
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('settings', ['key' => 'secondary_logo']);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_secondary_logo_row_is_created_on_first_english_save(): void
    {
        Storage::fake('filament_public');
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(['setting_secondary_logo.en' => UploadedFile::fake()->image('secondary.png')])
            ->call('save')
            ->assertHasNoErrors();

        $created = Setting::query()->where('key', 'secondary_logo')->sole();
        $stored = json_decode($created->value, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['en', 'ar'], array_keys($stored));
        $this->assertNotEmpty($stored['en']);
        $this->assertNull($stored['ar']);
        Storage::disk('filament_public')->assertExists($stored['en']);
        $this->assertSame(SettingValueType::Image, $created->value_type);
        $this->assertSame('general', $created->group);
        $this->assertTrue($created->is_public);

        $activity = Activity::query()->latest('id')->first();

        $this->assertSame('secondary_logo', $activity->properties['key']);
        $this->assertNull($activity->properties['old_value']);
        $this->assertSame($created->value, $activity->properties['new_value']);
    }

    public function test_secondary_logo_row_is_created_on_first_arabic_save(): void
    {
        Storage::fake('filament_public');
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(['setting_secondary_logo.ar' => UploadedFile::fake()->image('secondary-ar.png')])
            ->call('save')
            ->assertHasNoErrors();

        $created = Setting::query()->where('key', 'secondary_logo')->sole();
        $stored = json_decode($created->value, true, flags: JSON_THROW_ON_ERROR);

        $this->assertNull($stored['en']);
        $this->assertNotEmpty($stored['ar']);
        Storage::disk('filament_public')->assertExists($stored['ar']);
        $this->assertSame(SettingValueType::Image, $created->value_type);
    }

    /** Once the row exists its stored value pre-fills the same key-based inputs. */
    public function test_existing_secondary_logo_row_prefills_the_inputs(): void
    {
        // The stored files must exist on the disk or FileUpload drops the
        // path from its state when the form is hydrated.
        $disk = Storage::fake('filament_public');
        $disk->put('settings/old.png', 'png');
        $disk->put('settings/old-ar.png', 'png');

        $this->imageSetting('secondary_logo', json_encode(['en' => 'settings/old.png', 'ar' => 'settings/old-ar.png']));

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertFormSet([
                'setting_secondary_logo.en' => 'settings/old.png',
                'setting_secondary_logo.ar' => 'settings/old-ar.png',
            ]);
    }

    public function test_existing_secondary_logo_row_is_updated_not_duplicated(): void
    {
        Storage::fake('filament_public');

        $existing = $this->imageSetting('secondary_logo', '');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(['setting_secondary_logo.en' => UploadedFile::fake()->image('new.png')])
            ->call('save')
            ->assertHasNoErrors();

        $fresh = $existing->fresh();
        $stored = json_decode($fresh->value, true, flags: JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($stored['en']);
        Storage::disk('filament_public')->assertExists($stored['en']);
        $this->assertSame(1, Setting::query()->where('key', 'secondary_logo')->count());
    }

    // ─── Bilingual logos (site_logo seeded, secondary_logo code-defined) ─────

    private function imageSetting(string $key, ?string $value): Setting
    {
        return Setting::factory()->create([
            'key' => $key,
            'value' => $value,
            'value_type' => SettingValueType::Image,
            'group' => 'general',
            'is_public' => true,
        ]);
    }

    /**
     * Every public surface a logo is read from, for one locale: the
     * site-wide chrome endpoint, the grouped settings endpoint and the home
     * payload — all must stay plain URL strings.
     *
     * @return array{site_logo_url: mixed, settings: mixed, home: mixed}
     */
    private function publicLogo(string $key, string $locale): array
    {
        $groups = $this->getJson('/api/public/home?lang='.$locale)->assertOk()->json('data.settings');

        return [
            'site_logo_url' => $this->getJson('/api/settings?lang='.$locale)->assertOk()->json('data.site_logo_url'),
            'settings' => $this->publicSettingValue($key, $locale),
            'home' => collect($groups)->flatten(1)->firstWhere('key', $key)['value'] ?? null,
        ];
    }

    public function test_the_general_tab_renders_the_four_logo_inputs(): void
    {
        $logo = $this->imageSetting('site_logo', '');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertSee(__('admin.cms.settings_site_logo_en'))
            ->assertSee(__('admin.cms.settings_site_logo_ar'))
            ->assertSee(__('admin.cms.settings_secondary_logo_en'))
            ->assertSee(__('admin.cms.settings_secondary_logo_ar'))
            ->assertFormSet([
                "setting_{$logo->id}.en" => null,
                "setting_{$logo->id}.ar" => null,
            ]);
    }

    public function test_english_primary_logo_is_saved_and_served_to_both_locales(): void
    {
        Storage::fake('filament_public');
        $logo = $this->imageSetting('site_logo', '');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(["setting_{$logo->id}.en" => UploadedFile::fake()->image('logo-en.png')])
            ->call('save')
            ->assertHasNoErrors();

        $logo->refresh();
        $stored = json_decode($logo->value, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(SettingValueType::Image, $logo->value_type);
        $this->assertNotEmpty($stored['en']);
        $this->assertNull($stored['ar']);
        Storage::disk('filament_public')->assertExists($stored['en']);

        $url = Storage::disk('public')->url($stored['en']);
        $expected = ['site_logo_url' => $url, 'settings' => $url, 'home' => $url];

        $this->assertSame($expected, $this->publicLogo('site_logo', 'en'));
        $this->assertSame($expected, $this->publicLogo('site_logo', 'ar'));
    }

    public function test_arabic_primary_logo_is_saved_and_served_only_to_arabic(): void
    {
        $disk = Storage::fake('filament_public');
        $disk->put('settings/logo-en.png', 'png');
        $logo = $this->imageSetting('site_logo', json_encode(['en' => 'settings/logo-en.png', 'ar' => null]));

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertFormSet(["setting_{$logo->id}.en" => 'settings/logo-en.png', "setting_{$logo->id}.ar" => null])
            ->fillForm(["setting_{$logo->id}.ar" => UploadedFile::fake()->image('logo-ar.png')])
            ->call('save')
            ->assertHasNoErrors();

        $logo->refresh();
        $stored = json_decode($logo->value, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('settings/logo-en.png', $stored['en']);
        $this->assertNotEmpty($stored['ar']);
        $this->assertNotSame($stored['en'], $stored['ar']);
        Storage::disk('filament_public')->assertExists($stored['ar']);
        $this->assertSame(1, Setting::query()->where('key', 'site_logo')->count());

        $englishUrl = Storage::disk('public')->url('settings/logo-en.png');
        $arabicUrl = Storage::disk('public')->url($stored['ar']);

        $this->assertSame(['site_logo_url' => $englishUrl, 'settings' => $englishUrl, 'home' => $englishUrl], $this->publicLogo('site_logo', 'en'));
        $this->assertSame(['site_logo_url' => $arabicUrl, 'settings' => $arabicUrl, 'home' => $arabicUrl], $this->publicLogo('site_logo', 'ar'));
    }

    public function test_english_and_arabic_secondary_logos_are_served_per_locale(): void
    {
        $this->imageSetting('secondary_logo', json_encode(['en' => 'settings/second-en.png', 'ar' => 'settings/second-ar.png']));

        $this->assertSame(Storage::disk('public')->url('settings/second-en.png'), $this->publicSettingValue('secondary_logo', 'en'));
        $this->assertSame(Storage::disk('public')->url('settings/second-ar.png'), $this->publicSettingValue('secondary_logo', 'ar'));
    }

    public function test_secondary_logo_arabic_falls_back_to_english(): void
    {
        $this->imageSetting('secondary_logo', json_encode(['en' => 'settings/second-en.png', 'ar' => null]));

        $englishUrl = Storage::disk('public')->url('settings/second-en.png');

        $this->assertSame($englishUrl, $this->publicSettingValue('secondary_logo', 'en'));
        $this->assertSame($englishUrl, $this->publicSettingValue('secondary_logo', 'ar'));
    }

    /** The exact production state: a plain path saved before the logos became bilingual. */
    public function test_legacy_plain_path_logo_prefills_english_and_is_not_modified_by_opening_the_page(): void
    {
        Storage::fake('filament_public')->put('settings/logo.png', 'png');
        $logo = $this->imageSetting('site_logo', 'settings/logo.png');
        $updatedAt = $logo->updated_at;

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertFormSet([
                "setting_{$logo->id}.en" => 'settings/logo.png',
                "setting_{$logo->id}.ar" => null,
            ]);

        $logo->refresh();
        $this->assertSame('settings/logo.png', $logo->value);
        $this->assertSame(SettingValueType::Image, $logo->value_type);
        $this->assertTrue($updatedAt->equalTo($logo->updated_at));
    }

    public function test_legacy_plain_path_logo_is_served_as_english_and_arabic_falls_back_to_it(): void
    {
        $this->imageSetting('site_logo', 'settings/logo.png');
        $this->imageSetting('secondary_logo', 'settings/secondary.png');

        $url = Storage::disk('public')->url('settings/logo.png');
        $expected = ['site_logo_url' => $url, 'settings' => $url, 'home' => $url];

        $this->assertSame($expected, $this->publicLogo('site_logo', 'en'));
        $this->assertSame($expected, $this->publicLogo('site_logo', 'ar'));

        $secondaryUrl = Storage::disk('public')->url('settings/secondary.png');
        $this->assertSame($secondaryUrl, $this->publicSettingValue('secondary_logo', 'en'));
        $this->assertSame($secondaryUrl, $this->publicSettingValue('secondary_logo', 'ar'));
    }

    public function test_legacy_plain_path_logo_keeps_english_when_arabic_is_added(): void
    {
        Storage::fake('filament_public')->put('settings/logo.png', 'png');
        $logo = $this->imageSetting('site_logo', 'settings/logo.png');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(["setting_{$logo->id}.ar" => UploadedFile::fake()->image('logo-ar.png')])
            ->call('save')
            ->assertHasNoErrors();

        $logo->refresh();
        $stored = json_decode($logo->value, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(SettingValueType::Image, $logo->value_type);
        $this->assertSame('settings/logo.png', $stored['en']);
        $this->assertNotEmpty($stored['ar']);
        $this->assertSame(1, Setting::query()->where('key', 'site_logo')->count());
    }

    public function test_logo_api_values_stay_plain_url_strings_in_both_locales(): void
    {
        $this->imageSetting('site_logo', json_encode(['en' => 'settings/logo-en.png', 'ar' => 'settings/logo-ar.png']));

        foreach (['en', 'ar'] as $locale) {
            $siteSettings = $this->getJson('/api/settings?lang='.$locale)->assertOk()->json('data');
            $this->assertIsString($siteSettings['site_logo_url']);

            $row = collect($this->getJson('/api/public/settings?lang='.$locale)->assertOk()->json('data.general'))
                ->firstWhere('key', 'site_logo');
            $this->assertSame(['key', 'value', 'group'], array_keys($row));
            $this->assertIsString($row['value']);
            $this->assertStringEndsWith("/storage/settings/logo-{$locale}.png", $row['value']);
        }
    }

    public function test_empty_logo_is_published_as_null_in_both_locales(): void
    {
        $this->imageSetting('site_logo', '');

        $this->assertSame(['site_logo_url' => null, 'settings' => null, 'home' => null], $this->publicLogo('site_logo', 'en'));
        $this->assertSame(['site_logo_url' => null, 'settings' => null, 'home' => null], $this->publicLogo('site_logo', 'ar'));
    }

    // ─── Bilingual office address (code-defined, never seeded) ───────────────

    private const LEGACY_ADDRESS = '129 Othman Ibn Affan St., Al Nozha – Cairo - Egypt';

    private const ARABIC_ADDRESS = '129 شارع عثمان بن عفان، النزهة – القاهرة - مصر';

    private function legacyAddressRow(): Setting
    {
        return Setting::factory()->create([
            'key' => 'contact_address',
            'value' => self::LEGACY_ADDRESS,
            'value_type' => SettingValueType::String,
            'group' => 'contact',
            'is_public' => true,
        ]);
    }

    private function bilingualAddressRow(string $english = 'English', ?string $arabic = 'عربي'): Setting
    {
        return Setting::factory()->create([
            'key' => 'contact_address',
            'value' => json_encode(['en' => $english, 'ar' => $arabic], JSON_UNESCAPED_UNICODE),
            'value_type' => SettingValueType::Json,
            'group' => 'contact',
            'is_public' => true,
        ]);
    }

    private function publicSettingValue(string $key, string $locale): mixed
    {
        $groups = $this->getJson('/api/public/settings?lang='.$locale)->assertOk()->json('data');

        return collect($groups)->flatten(1)->firstWhere('key', $key)['value'] ?? null;
    }

    /**
     * The page endpoint needs the Contact Us page itself (page content only —
     * PageSectionSeeder writes no settings rows).
     *
     * @return array{contact: mixed, page: mixed, settings: mixed}
     */
    private function publicAddress(string $locale): array
    {
        if (! Page::query()->where('key', 'contact-us')->exists()) {
            $this->seed(PageSectionSeeder::class);
        }

        $sections = $this->getJson('/api/public/pages/contact-us?lang='.$locale)->assertOk()->json('data.sections') ?? [];

        return [
            'contact' => $this->getJson('/api/contact?lang='.$locale)->assertOk()->json('data.info.address'),
            'page' => collect($sections)->firstWhere('section_key', 'get_in_touch')['data']['address'] ?? null,
            'settings' => $this->publicSettingValue('contact_address', $locale),
        ];
    }

    // Case C — no row exists

    public function test_office_address_inputs_render_without_a_database_row(): void
    {
        $this->stringSetting('site_name', 'Example Site');
        $this->assertDatabaseMissing('settings', ['key' => 'contact_address']);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertSee(__('admin.cms.settings_office_address_en'))
            ->assertSee(__('admin.cms.settings_office_address_ar'))
            ->assertFormSet([
                'setting_contact_address.en' => null,
                'setting_contact_address.ar' => null,
            ]);

        $this->assertTrue($component->instance()->getGroupedSettings()['contact']->contains('key', 'contact_address'));
        $this->assertDatabaseMissing('settings', ['key' => 'contact_address']);
    }

    public function test_saving_without_an_address_does_not_insert_a_row(): void
    {
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('settings', ['key' => 'contact_address']);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_public_endpoints_return_no_address_and_create_no_row_when_none_is_set(): void
    {
        $this->assertSame(['contact' => null, 'page' => null, 'settings' => null], $this->publicAddress('en'));
        $this->assertSame(['contact' => null, 'page' => null, 'settings' => null], $this->publicAddress('ar'));
        $this->assertDatabaseMissing('settings', ['key' => 'contact_address']);
    }

    public function test_first_save_creates_exactly_one_json_typed_address_row(): void
    {
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm([
                'setting_contact_address.en' => '10 Downing St., London',
                'setting_contact_address.ar' => '10 شارع داونينج، لندن',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $created = Setting::query()->where('key', 'contact_address')->sole();

        $this->assertSame(SettingValueType::Json, $created->value_type);
        $this->assertSame('contact', $created->group);
        $this->assertTrue($created->is_public);
        $this->assertSame(
            ['en' => '10 Downing St., London', 'ar' => '10 شارع داونينج، لندن'],
            json_decode($created->value, true, flags: JSON_THROW_ON_ERROR),
        );

        $this->assertSame(['contact' => '10 Downing St., London', 'page' => '10 Downing St., London', 'settings' => '10 Downing St., London'], $this->publicAddress('en'));
        $this->assertSame(['contact' => '10 شارع داونينج، لندن', 'page' => '10 شارع داونينج، لندن', 'settings' => '10 شارع داونينج، لندن'], $this->publicAddress('ar'));

        $activity = Activity::query()->latest('id')->first();
        $this->assertSame('contact_address', $activity->properties['key']);
        $this->assertNull($activity->properties['old_value']);
    }

    // Case A — legacy production row, no seeder run

    public function test_legacy_string_row_prefills_english_and_is_not_modified_by_opening_the_page(): void
    {
        $address = $this->legacyAddressRow();
        $updatedAt = $address->updated_at;

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertFormSet([
                'setting_contact_address.en' => self::LEGACY_ADDRESS,
                'setting_contact_address.ar' => null,
            ]);

        $address->refresh();
        $this->assertSame(self::LEGACY_ADDRESS, $address->value);
        $this->assertSame(SettingValueType::String, $address->value_type);
        $this->assertTrue($updatedAt->equalTo($address->updated_at));
        $this->assertSame(1, Setting::query()->where('key', 'contact_address')->count());
    }

    public function test_legacy_string_row_is_served_as_english_and_arabic_falls_back_to_it(): void
    {
        $this->legacyAddressRow();

        $expected = ['contact' => self::LEGACY_ADDRESS, 'page' => self::LEGACY_ADDRESS, 'settings' => self::LEGACY_ADDRESS];
        $this->assertSame($expected, $this->publicAddress('en'));
        $this->assertSame($expected, $this->publicAddress('ar'));
    }

    /** The exact production upgrade: deploy, no seeder, admin adds Arabic. */
    public function test_legacy_string_row_is_upgraded_to_json_on_first_save_preserving_english(): void
    {
        $address = $this->legacyAddressRow();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(['setting_contact_address.ar' => self::ARABIC_ADDRESS])
            ->call('save')
            ->assertHasNoErrors();

        $address->refresh();
        $this->assertSame(SettingValueType::Json, $address->value_type);
        $this->assertSame(
            ['en' => self::LEGACY_ADDRESS, 'ar' => self::ARABIC_ADDRESS],
            json_decode($address->value, true, flags: JSON_THROW_ON_ERROR),
        );
        $this->assertSame(1, Setting::query()->where('key', 'contact_address')->count());

        $this->assertSame(['contact' => self::LEGACY_ADDRESS, 'page' => self::LEGACY_ADDRESS, 'settings' => self::LEGACY_ADDRESS], $this->publicAddress('en'));
        $this->assertSame(['contact' => self::ARABIC_ADDRESS, 'page' => self::ARABIC_ADDRESS, 'settings' => self::ARABIC_ADDRESS], $this->publicAddress('ar'));
    }

    /** A String-typed row saved with no edits is still converted, so a JSON value never sits under a String type. */
    public function test_legacy_string_row_is_converted_even_when_saved_unchanged(): void
    {
        $address = $this->legacyAddressRow();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save')
            ->assertHasNoErrors();

        $address->refresh();
        $this->assertSame(SettingValueType::Json, $address->value_type);
        $this->assertSame(['en' => self::LEGACY_ADDRESS, 'ar' => null], json_decode($address->value, true));
        $this->assertSame(self::LEGACY_ADDRESS, $this->publicSettingValue('contact_address', 'ar'));
    }

    // Case B — already bilingual row

    public function test_bilingual_row_prefills_both_inputs_and_is_updated_in_place(): void
    {
        $address = $this->bilingualAddressRow();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertFormSet([
                'setting_contact_address.en' => 'English',
                'setting_contact_address.ar' => 'عربي',
            ])
            ->fillForm([
                'setting_contact_address.en' => '10 Downing St., London',
                'setting_contact_address.ar' => '10 شارع داونينج، لندن',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(
            ['en' => '10 Downing St., London', 'ar' => '10 شارع داونينج، لندن'],
            json_decode($address->fresh()->value, true, flags: JSON_THROW_ON_ERROR),
        );
        $this->assertSame(1, Setting::query()->where('key', 'contact_address')->count());
    }

    public function test_saving_the_address_unchanged_does_not_touch_the_row(): void
    {
        $address = $this->bilingualAddressRow();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(json_encode(['en' => 'English', 'ar' => 'عربي'], JSON_UNESCAPED_UNICODE), $address->fresh()->value);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_clearing_the_arabic_address_stores_null_so_the_api_falls_back_to_english(): void
    {
        $address = $this->bilingualAddressRow();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(['setting_contact_address.ar' => ''])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['en' => 'English', 'ar' => null], json_decode($address->fresh()->value, true));
        $this->assertSame('English', $this->publicAddress('ar')['contact']);
    }

    public function test_contact_phones_and_structured_working_hours_are_editable(): void
    {
        $this->seed(CmsSeeder::class);

        $phones = Setting::query()->where('key', 'contact_phones')->firstOrFail();
        $fromDay = Setting::query()->where('key', 'contact_working_hours_from_day')->firstOrFail();
        $toDay = Setting::query()->where('key', 'contact_working_hours_to_day')->firstOrFail();
        $fromTime = Setting::query()->where('key', 'contact_working_hours_from_time')->firstOrFail();
        $toTime = Setting::query()->where('key', 'contact_working_hours_to_time')->firstOrFail();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->set("data.setting_{$phones->id}", [
                ['phone' => '+20 111 111 1111'],
                ['phone' => '+20 222 222 2222'],
            ])
            ->set("data.setting_{$fromDay->id}", 'monday')
            ->set("data.setting_{$toDay->id}", 'friday')
            ->set("data.setting_{$fromTime->id}", '08:30')
            ->set("data.setting_{$toTime->id}", '17:15')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(
            ['+20 111 111 1111', '+20 222 222 2222'],
            json_decode($phones->fresh()->value, true, flags: JSON_THROW_ON_ERROR),
        );
        $this->assertSame('monday', $fromDay->fresh()->value);
        $this->assertSame('friday', $toDay->fresh()->value);
        $this->assertSame('08:30', $fromTime->fresh()->value);
        $this->assertSame('17:15', $toTime->fresh()->value);
    }

    // ─── Bilingual tagline & copyright (seeded rows, id-based state path) ────

    /** @return array{0: Setting, 1: Setting} */
    private function legacyTaglineAndCopyrightRows(): array
    {
        return [
            $this->stringSetting('site_tagline', 'Technology. Creativity. Real Impact.'),
            Setting::factory()->create([
                'key' => 'footer_copyright',
                'value' => 'Copyright © All rights reserved to Example Site',
                'value_type' => SettingValueType::String,
                'group' => 'footer',
                'is_public' => true,
            ]),
        ];
    }

    public function test_legacy_tagline_and_copyright_rows_prefill_english_and_are_served_unchanged(): void
    {
        [$tagline, $copyright] = $this->legacyTaglineAndCopyrightRows();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertFormSet([
                "setting_{$tagline->id}.en" => 'Technology. Creativity. Real Impact.',
                "setting_{$tagline->id}.ar" => null,
                "setting_{$copyright->id}.en" => 'Copyright © All rights reserved to Example Site',
                "setting_{$copyright->id}.ar" => null,
            ]);

        $this->assertSame(SettingValueType::String, $tagline->fresh()->value_type);
        $this->assertSame('Technology. Creativity. Real Impact.', $this->publicSettingValue('site_tagline', 'ar'));
        $this->assertSame('Copyright © All rights reserved to Example Site', $this->publicSettingValue('footer_copyright', 'ar'));
        $this->assertSame('Copyright © All rights reserved to Example Site', $this->getJson('/api/settings?lang=ar')->assertOk()->json('data.footer_copyright'));
    }

    public function test_tagline_and_copyright_english_and_arabic_are_saved_and_served_per_locale(): void
    {
        [$tagline, $copyright] = $this->legacyTaglineAndCopyrightRows();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm([
                "setting_{$tagline->id}.ar" => 'التكنولوجيا. الإبداع. تأثير حقيقي.',
                "setting_{$copyright->id}.en" => '© 2030 Example Site LLC',
                "setting_{$copyright->id}.ar" => '© 2030 شركة مثال',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $tagline->refresh();
        $copyright->refresh();

        $this->assertSame(SettingValueType::Json, $tagline->value_type);
        $this->assertSame(SettingValueType::Json, $copyright->value_type);
        $this->assertSame(
            ['en' => 'Technology. Creativity. Real Impact.', 'ar' => 'التكنولوجيا. الإبداع. تأثير حقيقي.'],
            json_decode($tagline->value, true, flags: JSON_THROW_ON_ERROR),
        );
        $this->assertSame(
            ['en' => '© 2030 Example Site LLC', 'ar' => '© 2030 شركة مثال'],
            json_decode($copyright->value, true, flags: JSON_THROW_ON_ERROR),
        );
        $this->assertSame(1, Setting::query()->where('key', 'site_tagline')->count());
        $this->assertSame(1, Setting::query()->where('key', 'footer_copyright')->count());

        // Reopening the page shows both languages in their own inputs.
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertFormSet([
                "setting_{$tagline->id}.en" => 'Technology. Creativity. Real Impact.',
                "setting_{$tagline->id}.ar" => 'التكنولوجيا. الإبداع. تأثير حقيقي.',
                "setting_{$copyright->id}.en" => '© 2030 Example Site LLC',
                "setting_{$copyright->id}.ar" => '© 2030 شركة مثال',
            ]);

        // Public API keeps a plain string per locale.
        $this->assertSame('Technology. Creativity. Real Impact.', $this->publicSettingValue('site_tagline', 'en'));
        $this->assertSame('التكنولوجيا. الإبداع. تأثير حقيقي.', $this->publicSettingValue('site_tagline', 'ar'));
        $this->assertSame('© 2030 Example Site LLC', $this->publicSettingValue('footer_copyright', 'en'));
        $this->assertSame('© 2030 شركة مثال', $this->publicSettingValue('footer_copyright', 'ar'));

        $landingEn = $this->getJson('/api/settings?lang=en')->assertOk()->json('data');
        $landingAr = $this->getJson('/api/settings?lang=ar')->assertOk()->json('data');

        $this->assertSame('© 2030 Example Site LLC', $landingEn['footer_copyright']);
        $this->assertSame('© 2030 Example Site LLC', $landingEn['footer']['copyright']);
        $this->assertSame('© 2030 شركة مثال', $landingAr['footer_copyright']);
        $this->assertSame('© 2030 شركة مثال', $landingAr['footer']['copyright']);
    }

    public function test_clearing_the_arabic_tagline_falls_back_to_english_on_the_api(): void
    {
        $tagline = Setting::factory()->create([
            'key' => 'site_tagline',
            'value' => json_encode(['en' => 'English tagline', 'ar' => 'شعار عربي'], JSON_UNESCAPED_UNICODE),
            'value_type' => SettingValueType::Json,
            'group' => 'general',
            'is_public' => true,
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(["setting_{$tagline->id}.ar" => ''])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['en' => 'English tagline', 'ar' => null], json_decode($tagline->fresh()->value, true));
        $this->assertSame('English tagline', $this->publicSettingValue('site_tagline', 'ar'));
    }

    public function test_saving_bilingual_tagline_and_copyright_unchanged_does_not_touch_the_rows(): void
    {
        $tagline = Setting::factory()->create([
            'key' => 'site_tagline',
            'value' => json_encode(['en' => 'English tagline', 'ar' => 'شعار عربي'], JSON_UNESCAPED_UNICODE),
            'value_type' => SettingValueType::Json,
            'group' => 'general',
            'is_public' => true,
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(json_encode(['en' => 'English tagline', 'ar' => 'شعار عربي'], JSON_UNESCAPED_UNICODE), $tagline->fresh()->value);
        $this->assertDatabaseCount('activity_log', 0);
    }
}
