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

    // ─── Logos: one file per theme, not per language ─────────────────────────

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

    private function publicSettingValue(string $key, string $locale): mixed
    {
        $groups = $this->getJson('/api/public/settings?lang='.$locale)->assertOk()->json('data');

        return collect($groups)->flatten(1)->firstWhere('key', $key)['value'] ?? null;
    }

    /** The logo URLs the site's header and footer read, in one request. */
    private function chromeLogos(): array
    {
        if (! Page::query()->where('key', 'shared')->exists()) {
            $this->seed(PageSectionSeeder::class);
        }

        $sections = collect($this->getJson('/api/public/pages/shared/sections')->assertOk()->json('data.sections'))
            ->keyBy('section_key');

        return [
            'light' => $sections['header']['data']['logo_light_url'] ?? null,
            'dark' => $sections['header']['data']['logo_dark_url'] ?? null,
        ];
    }

    public function test_the_general_tab_renders_one_logo_input_per_theme(): void
    {
        $logo = $this->imageSetting('site_logo', '');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertSee(__('admin.cms.settings_keys.site_logo'))
            ->assertSee(__('admin.cms.settings_keys.site_logo_dark'))
            // A brand mark is one file, the same in every language.
            ->assertDontSee(__('admin.cms.settings_keys.site_logo').' (English)')
            ->assertFormSet(["setting_{$logo->id}" => null]);
    }

    /** The dark logo's input exists in code, so it renders before any row carries the key. */
    public function test_the_dark_logo_input_renders_without_a_database_row(): void
    {
        $this->stringSetting('site_name', 'Example Site');

        $this->assertDatabaseMissing('settings', ['key' => 'site_logo_dark']);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertFormSet(['setting_site_logo_dark' => null]);

        $general = $component->instance()->getGroupedSettings()['general'];

        $this->assertTrue($general->contains('key', 'site_logo_dark'));
    }

    public function test_saving_without_a_dark_logo_does_not_insert_an_empty_row(): void
    {
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('settings', ['key' => 'site_logo_dark']);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_the_dark_logo_row_is_created_on_first_save_and_never_duplicated(): void
    {
        Storage::fake('filament_public');
        $this->stringSetting('site_name', 'Example Site');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(['setting_site_logo_dark' => UploadedFile::fake()->image('dark.png')])
            ->call('save')
            ->assertHasNoErrors();

        $row = Setting::query()->where('key', 'site_logo_dark')->sole();

        $this->assertSame(SettingValueType::Image, $row->value_type);
        $this->assertSame('general', $row->group);
        $this->assertTrue($row->is_public);
        Storage::disk('filament_public')->assertExists($row->value);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm(['setting_site_logo_dark' => UploadedFile::fake()->image('dark-2.png')])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(1, Setting::query()->where('key', 'site_logo_dark')->count());
    }

    public function test_an_uploaded_logo_is_served_to_the_site_chrome_as_a_url(): void
    {
        Storage::fake('filament_public');
        $this->imageSetting('site_logo', '');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm([
                'setting_'.Setting::query()->where('key', 'site_logo')->value('id') => UploadedFile::fake()->image('light.png'),
                'setting_site_logo_dark' => UploadedFile::fake()->image('dark.png'),
            ])
            ->call('save')
            ->assertHasNoErrors();

        $logos = $this->chromeLogos();

        $this->assertStringStartsWith('http', $logos['light']);
        $this->assertStringStartsWith('http', $logos['dark']);
        $this->assertNotSame($logos['light'], $logos['dark']);
        // The public settings endpoint publishes a URL, never a storage path.
        $this->assertSame($logos['light'], $this->publicSettingValue('site_logo', 'en'));
    }

    public function test_no_logo_is_published_as_null_so_the_site_keeps_its_own_artwork(): void
    {
        $this->imageSetting('site_logo', '');

        $this->assertSame(['light' => null, 'dark' => null], $this->chromeLogos());
        $this->assertNull($this->publicSettingValue('site_logo', 'en'));
    }

    public function test_a_logo_row_written_before_the_key_stopped_being_bilingual_still_prefills_and_is_served(): void
    {
        Storage::fake('filament_public')->put('settings/logo.png', 'png');

        $legacy = Setting::factory()->create([
            'key' => 'site_logo',
            'value' => json_encode(['en' => 'settings/logo.png', 'ar' => null], JSON_UNESCAPED_UNICODE),
            'value_type' => SettingValueType::Image,
            'group' => 'general',
            'is_public' => true,
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertFormSet(["setting_{$legacy->id}" => 'settings/logo.png']);

        // Opening the page must not rewrite the row.
        $this->assertSame($legacy->value, $legacy->fresh()->value);
        $this->assertStringEndsWith('settings/logo.png', (string) $this->publicSettingValue('site_logo', 'en'));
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

    /**
     * Every public surface the office address is read from: the site-wide
     * chrome the header and footer fetch, and the grouped settings endpoint.
     *
     * @return array{chrome: mixed, settings: mixed}
     */
    private function publicAddress(string $locale): array
    {
        if (! Page::query()->where('key', 'shared')->exists()) {
            $this->seed(PageSectionSeeder::class);
        }

        $sections = collect($this->getJson('/api/public/pages/shared/sections?lang='.$locale)->assertOk()->json('data.sections'))
            ->keyBy('section_key');

        return [
            'chrome' => $sections['footer_brand']['data']['address'] ?? null,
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
        $this->assertSame(['chrome' => null, 'settings' => null], $this->publicAddress('en'));
        $this->assertSame(['chrome' => null, 'settings' => null], $this->publicAddress('ar'));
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

        $this->assertSame(['chrome' => '10 Downing St., London', 'settings' => '10 Downing St., London'], $this->publicAddress('en'));
        $this->assertSame(['chrome' => '10 شارع داونينج، لندن', 'settings' => '10 شارع داونينج، لندن'], $this->publicAddress('ar'));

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

        $expected = ['chrome' => self::LEGACY_ADDRESS, 'settings' => self::LEGACY_ADDRESS];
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

        $this->assertSame(['chrome' => self::LEGACY_ADDRESS, 'settings' => self::LEGACY_ADDRESS], $this->publicAddress('en'));
        $this->assertSame(['chrome' => self::ARABIC_ADDRESS, 'settings' => self::ARABIC_ADDRESS], $this->publicAddress('ar'));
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
        $this->assertSame('English', $this->publicAddress('ar')['chrome']);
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

    // ─── The site's own name and tagline ─────────────────────────────────────

    public function test_the_site_name_and_tagline_are_single_values_saved_and_served_as_they_are(): void
    {
        $name = $this->stringSetting('site_name', 'TheVTravel');
        $tagline = $this->stringSetting('site_tagline', 'Journeys across Egypt');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertFormSet([
                "setting_{$name->id}" => 'TheVTravel',
                "setting_{$tagline->id}" => 'Journeys across Egypt',
            ])
            ->fillForm(["setting_{$tagline->id}" => 'Private journeys across Egypt'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Private journeys across Egypt', $tagline->fresh()->value);
        $this->assertSame('Private journeys across Egypt', $this->publicSettingValue('site_tagline', 'en'));
        // Not a per-language value: the same string in every locale.
        $this->assertSame('Private journeys across Egypt', $this->publicSettingValue('site_tagline', 'zh'));
    }
}
