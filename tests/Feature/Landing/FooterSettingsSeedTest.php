<?php

namespace Tests\Feature\Landing;

use App\Enums\SettingValueType;
use App\Models\Setting;
use Database\Seeders\CmsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The site footer (design/Home Page.png) is global chrome, so its defaults
 * live in the `footer` settings group seeded by CmsSeeder — not in any Home
 * page section. Pins the seeded keys/values, that they reach the frontend
 * through both settings endpoints localized, and that re-seeding adds new
 * keys without ever reverting a value an admin saved.
 */
class FooterSettingsSeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_every_footer_block_the_design_shows(): void
    {
        $this->seed(CmsSeeder::class);

        $footer = Setting::query()->where('group', 'footer')->pluck('value', 'key');

        $this->assertSame('Copyright © All rights reserved to Pulvent', $footer['footer_copyright']);
        $this->assertSame('/contact-us', $footer['footer_cta_button_url']);

        $json = fn (string $key): array => json_decode($footer[$key], true);

        $this->assertStringStartsWith('We combine technology, creativity, and expertise', $json('footer_description')['en']);
        $this->assertNotEmpty($json('footer_description')['ar']);
        $this->assertSame(['en' => 'Quick Links', 'ar' => 'روابط سريعة'], $json('footer_quick_links_title'));
        $this->assertSame(['en' => 'Solution', 'ar' => 'الحلول'], $json('footer_solutions_title'));
        $this->assertSame(['en' => "Let's Build Together", 'ar' => 'لنبنِ معًا'], $json('footer_cta_title'));
        $this->assertSame(['en' => "Have a project in mind? We'd love to hear from you.", 'ar' => 'لديك مشروع في بالك؟ يسعدنا أن نسمع منك.'], $json('footer_cta_description'));
        $this->assertSame(['en' => "Let's Build", 'ar' => 'لنبدأ البناء'], $json('footer_cta_button_text'));

        $this->assertSame(
            ['Home', 'About Us', 'Services', 'Our Work', 'Careers', 'Contact Us'],
            array_column(array_column($json('footer_quick_links'), 'label'), 'en'),
        );
        $this->assertSame(
            ['/', '/about-us', '/services', '/projects', '/careers', '/contact-us'],
            array_column($json('footer_quick_links'), 'url'),
        );

        // Logo and social links are shared site settings, not footer copies.
        $this->assertDatabaseHas('settings', ['key' => 'site_logo', 'group' => 'general']);
        foreach (['instagram', 'facebook', 'linkedin', 'whatsapp', 'tiktok'] as $network) {
            $this->assertDatabaseHas('settings', ['key' => "social_{$network}", 'group' => 'social', 'value' => '']);
        }
    }

    public function test_footer_settings_are_public_and_localized_on_both_settings_endpoints(): void
    {
        $this->seed(CmsSeeder::class);

        $landing = $this->getJson('/api/settings?lang=ar')->assertOk()->json('data.footer');

        $this->assertSame('الحلول', $landing['solutions_title']);
        $this->assertSame('لنبدأ البناء', $landing['cta_button_text']);
        $this->assertSame('/contact-us', $landing['cta_button_url']);
        $this->assertSame('الرئيسية', $landing['quick_links'][0]['label']);
        $this->assertSame('/', $landing['quick_links'][0]['url']);
        $this->assertSame('Copyright © All rights reserved to Pulvent', $landing['copyright']);

        $grouped = collect($this->getJson('/api/public/settings')->assertOk()->json('data.footer'))->pluck('value', 'key');

        $this->assertSame("Let's Build Together", $grouped['footer_cta_title']);
        $this->assertSame('Our Work', $grouped['footer_quick_links'][3]['label']);
    }

    public function test_reseeding_is_idempotent_and_keeps_admin_edited_values(): void
    {
        $this->seed(CmsSeeder::class);

        Setting::query()->where('key', 'footer_copyright')->update(['value' => '© 2030 Example Site LLC']);
        Setting::query()->where('key', 'footer_cta_button_url')->update(['value' => '/book-a-call']);
        Setting::query()->where('key', 'footer_quick_links')->delete();

        $count = Setting::query()->count();

        $this->seed(CmsSeeder::class);

        $this->assertSame($count + 1, Setting::query()->count(), 'Only the deleted key is re-created.');
        $this->assertSame(1, Setting::query()->where('key', 'footer_copyright')->count());
        $this->assertSame('© 2030 Example Site LLC', Setting::query()->where('key', 'footer_copyright')->value('value'));
        $this->assertSame('/book-a-call', Setting::query()->where('key', 'footer_cta_button_url')->value('value'));
        $this->assertNotNull(Setting::query()->where('key', 'footer_quick_links')->first());
    }

    public function test_a_json_setting_seeded_as_a_plain_string_is_passed_through_not_nulled(): void
    {
        Setting::factory()->inGroup('footer')->create([
            'key' => 'footer_quick_links_title',
            'value' => 'Quick Links',
            'value_type' => SettingValueType::String,
        ]);

        $this->seed(CmsSeeder::class);

        $this->assertSame('Quick Links', $this->getJson('/api/settings')->assertOk()->json('data.footer.quick_links_title'));
    }
}
