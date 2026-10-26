<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Enums\SettingValueType;
use App\Models\BlogCategory;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Since Phase 3G, CmsSeeder no longer owns any Website Content `pages` rows
 * (about-us, privacy-policy, terms-and-conditions) — those are
 * fully owned by PageSectionSeeder + WebsiteContentDefinitions, which create
 * both the Page row and its section(s) from a single source of truth. The
 * FAQ catalogue moved out too: the published questions and their categories
 * are this project's own content and are imported by FaqSeeder.
 *
 * What is left is the data Website Content doesn't model: the blog
 * categories, and the Settings rows — the site's name, its logos, the
 * contact addresses and the social links that the header and footer read.
 */
class CmsSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedBlogCategories();
        $this->seedSettings();
    }

    private function seedBlogCategories(): void
    {
        $categories = [
            ['slug' => 'announcements', 'name' => ['en' => 'Announcements', 'ar' => 'إعلانات'], 'sort_order' => 1],
            ['slug' => 'tutorials', 'name' => ['en' => 'Tutorials', 'ar' => 'دروس'], 'sort_order' => 2],
            ['slug' => 'updates', 'name' => ['en' => 'Updates', 'ar' => 'تحديثات'], 'sort_order' => 3],
        ];

        foreach ($categories as $data) {
            BlogCategory::updateOrCreate(
                ['slug' => $data['slug']],
                array_merge($data, ['status' => ContentStatus::Published])
            );
        }
    }

    private function seedSettings(): void
    {
        $this->retireStarterSettings();

        $workingHours = $this->migrateLegacyContactSettings();

        $settings = [
            // ── General ──────────────────────────────────────────────────────
            ['key' => 'site_name', 'value' => 'TheVTravel', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Platform display name'],
            // The two logo files the site switches between. Left empty on
            // purpose: the frontend ships the brand artwork for both themes,
            // and a logo uploaded here replaces it.
            ['key' => 'site_logo', 'value' => '', 'value_type' => SettingValueType::Image, 'group' => 'general', 'is_public' => true, 'description' => 'Logo shown in the header and footer in light mode'],
            ['key' => 'site_logo_dark', 'value' => '', 'value_type' => SettingValueType::Image, 'group' => 'general', 'is_public' => true, 'description' => 'Logo shown in the header and footer in dark mode'],
            ['key' => 'site_tagline', 'value' => 'Journeys across Egypt', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Short tagline shown in browser tabs and metadata'],
            ['key' => 'contact_email', 'value' => 'hello@thevtravel.com', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Primary contact email, shown in the footer and on the Contact page'],
            ['key' => 'support_email', 'value' => 'support@thevtravel.com', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Email for help with an existing booking'],

            // ── Contact ───────────────────────────────────────────────────────
            // What the Contact page, the footer and the floating action
            // button read. The WhatsApp link below is the one place the
            // number lives: every "Chat on WhatsApp" button on the site is
            // disabled until it is set.
            ['key' => 'contact_phones', 'value' => json_encode([], JSON_THROW_ON_ERROR), 'value_type' => SettingValueType::Json, 'group' => 'contact', 'is_public' => true, 'description' => 'Ordered phone numbers shown on the Contact page'],
            ['key' => 'contact_address', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Office address shown on the Contact page'],
            ['key' => 'contact_working_hours_from_day', 'value' => $workingHours['from_day'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'First working day of the weekly office schedule'],
            ['key' => 'contact_working_hours_to_day', 'value' => $workingHours['to_day'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Last working day of the weekly office schedule'],
            ['key' => 'contact_working_hours_from_time', 'value' => $workingHours['from_time'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Office opening time in HH:MM format'],
            ['key' => 'contact_working_hours_to_time', 'value' => $workingHours['to_time'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Office closing time in HH:MM format'],
            ['key' => 'contact_map_url', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Google Maps link for the office location'],

            // ── Social ───────────────────────────────────────────────────────
            ['key' => 'social_twitter', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'social', 'is_public' => true, 'description' => 'Twitter/X profile URL'],
            ['key' => 'social_linkedin', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'social', 'is_public' => true, 'description' => 'LinkedIn profile URL'],
            ['key' => 'social_instagram', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'social', 'is_public' => true, 'description' => 'Instagram profile URL'],
            ['key' => 'social_facebook', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'social', 'is_public' => true, 'description' => 'Facebook page URL'],
            ['key' => 'social_youtube', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'social', 'is_public' => true, 'description' => 'YouTube channel URL'],
            ['key' => 'social_whatsapp', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'social', 'is_public' => true, 'description' => 'WhatsApp contact link'],
            ['key' => 'social_tiktok', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'social', 'is_public' => true, 'description' => 'TikTok profile URL'],
        ];

        // Seed-once for the value: a row that already exists keeps whatever
        // an admin saved on the Settings page, and only its metadata
        // (type/group/visibility/description) is refreshed. Re-running the
        // seeder therefore adds new keys without ever reverting edited ones.
        foreach ($settings as $data) {
            $setting = Setting::query()->firstOrNew(['key' => $data['key']]);

            if (! $setting->exists) {
                $setting->value = $data['value'];
            }

            $setting->fill([
                'value_type' => $data['value_type'],
                'group' => $data['group'],
                'is_public' => $data['is_public'],
                'description' => $data['description'],
            ])->save();
        }
    }

    /**
     * Converges the starter kit's own settings onto this project's.
     *
     * Two kinds of row:
     *
     *  - The identity rows — the site's name, its tagline, the addresses to
     *    write to. Rewritten to TheVTravel's, but only while they still hold
     *    the value the starter seeded: a value an administrator has since
     *    changed is theirs, and is left exactly as it is.
     *  - The rows that belonged to features this project replaced. The
     *    starter's home page content is page_sections now, and its footer
     *    copy is the `shared` Website Content page, so these rows have
     *    nothing left to configure — they are deleted rather than left for
     *    the public settings endpoint to publish as content nothing renders.
     *
     * @var array<string, string> key => the value the starter kit seeded
     */
    private const STARTER_SETTING_VALUES = [
        'site_name' => 'Pulvent',
        'site_tagline' => 'Technology. Creativity. Real Impact.',
        'contact_email' => 'mh3995945@gmail.com',
        'support_email' => 'support@example.test',
        'contact_address' => '129 Othman Ibn Affan St., Al Nozha – Cairo - Egypt',
        'contact_phones' => '["+20 120 252 252"]',
    ];

    /** @var list<string> Starter keys whose feature this project replaced. */
    private const RETIRED_SETTING_KEYS = [
        'hero_title', 'hero_subtitle', 'hero_description', 'hero_primary_cta_text',
        'hero_secondary_cta_text', 'how_it_works_title', 'features_title',
        'testimonials_title', 'cta_banner_title', 'cta_banner_description', 'faq_title',
        'footer_copyright', 'footer_contact_email', 'footer_description',
        'footer_quick_links_title', 'footer_quick_links', 'footer_customer_services_title',
        'footer_cta_title', 'footer_cta_description', 'footer_cta_button_text',
        'footer_cta_button_url',
    ];

    /** @var array<string, string> key => this project's value for a row still holding the starter's. */
    private const REPLACEMENT_SETTING_VALUES = [
        'site_name' => 'TheVTravel',
        'site_tagline' => 'Journeys across Egypt',
        'contact_email' => 'hello@thevtravel.com',
        'support_email' => 'support@thevtravel.com',
        'contact_address' => '',
        'contact_phones' => '[]',
    ];

    private function retireStarterSettings(): void
    {
        foreach (self::STARTER_SETTING_VALUES as $key => $starterValue) {
            Setting::query()
                ->where('key', $key)
                ->where('value', $starterValue)
                ->update(['value' => self::REPLACEMENT_SETTING_VALUES[$key]]);
        }

        Setting::query()->whereIn('key', self::RETIRED_SETTING_KEYS)->delete();
    }

    /**
     * Converge the two legacy scalar settings before the canonical rows are
     * seeded. Renaming preserves the row, its real value and its audit history.
     *
     * @return array{from_day: string, to_day: string, from_time: string, to_time: string}
     */
    private function migrateLegacyContactSettings(): array
    {
        $legacyPhone = Setting::query()->where('key', 'contact_phone')->first();
        $phones = Setting::query()->where('key', 'contact_phones')->first();

        if ($legacyPhone !== null && $phones === null) {
            $legacyPhone->update([
                'key' => 'contact_phones',
                'value' => json_encode(array_values(array_filter([$legacyPhone->value])), JSON_THROW_ON_ERROR),
                'value_type' => SettingValueType::Json,
            ]);
        } elseif ($legacyPhone !== null) {
            $legacyPhone->delete();
        }

        $defaults = [
            'from_day' => 'sunday',
            'to_day' => 'thursday',
            'from_time' => '09:00',
            'to_time' => '22:00',
        ];

        $legacyHours = Setting::query()->where('key', 'contact_working_hours')->first();

        if ($legacyHours === null) {
            return $defaults;
        }

        $parsed = $this->parseLegacyWorkingHours((string) $legacyHours->value) ?? $defaults;
        $fromDay = Setting::query()->where('key', 'contact_working_hours_from_day')->first();

        if ($fromDay === null) {
            $legacyHours->update([
                'key' => 'contact_working_hours_from_day',
                'value' => $parsed['from_day'],
            ]);
        } else {
            $legacyHours->delete();
        }

        return $parsed;
    }

    /** @return array{from_day: string, to_day: string, from_time: string, to_time: string}|null */
    private function parseLegacyWorkingHours(string $value): ?array
    {
        if (! preg_match('/^\s*([A-Za-z]+)\s*-\s*([A-Za-z]+)\s*,\s*(.+?)\s*-\s*(.+?)\s*$/', $value, $matches)) {
            return null;
        }

        try {
            return [
                'from_day' => strtolower($matches[1]),
                'to_day' => strtolower($matches[2]),
                'from_time' => Carbon::parse($matches[3])->format('H:i'),
                'to_time' => Carbon::parse($matches[4])->format('H:i'),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
