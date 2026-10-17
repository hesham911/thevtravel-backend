<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Enums\SettingValueType;
use App\Models\BlogCategory;
use App\Models\Faq;
use App\Models\FaqCategory;
use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * Since Phase 3G, CmsSeeder no longer owns any Website Content `pages` rows
 * (about-us, services, privacy-policy, terms-and-conditions) — those are
 * fully owned by PageSectionSeeder + WebsiteContentDefinitions, which create
 * both the Page row and its section(s) from a single source of truth. This
 * seeder is left with the data Website Content doesn't model: blog
 * categories, FAQ categories/FAQs, and settings.
 */
class CmsSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedBlogCategories();
        $this->seedFaqCategoriesAndFaqs();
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

    private function seedFaqCategoriesAndFaqs(): void
    {
        $faqData = [
            [
                'category' => ['slug' => 'general', 'name' => ['en' => 'General', 'ar' => 'عام'], 'sort_order' => 1],
                'faqs' => [
                    [
                        'question' => ['en' => 'What is this platform?', 'ar' => 'ما هي هذه المنصة؟'],
                        'answer' => [
                            'en' => 'Default placeholder answer. Replace it with a description of your product.',
                            'ar' => 'إجابة افتراضية مؤقتة. استبدلها بوصف منتجك.',
                        ],
                        'sort_order' => 1,
                    ],
                    [
                        'question' => ['en' => 'Is the platform available in multiple languages?', 'ar' => 'هل المنصة متاحة بلغات متعددة؟'],
                        'answer' => [
                            'en' => 'Yes, the platform is fully available in both Arabic and English.',
                            'ar' => 'نعم، المنصة متاحة بالكامل باللغتين العربية والإنجليزية.',
                        ],
                        'sort_order' => 2,
                    ],
                ],
            ],
            [
                'category' => ['slug' => 'getting-started', 'name' => ['en' => 'Getting Started', 'ar' => 'البدء'], 'sort_order' => 2],
                'faqs' => [
                    [
                        'question' => ['en' => 'How do I create an account?', 'ar' => 'كيف أنشئ حسابًا؟'],
                        'answer' => [
                            'en' => 'Default placeholder answer describing how to sign up and get started.',
                            'ar' => 'إجابة افتراضية مؤقتة توضح كيفية التسجيل والبدء.',
                        ],
                        'sort_order' => 1,
                    ],
                    [
                        'question' => ['en' => 'Can I change my account details later?', 'ar' => 'هل يمكنني تغيير بيانات حسابي لاحقًا؟'],
                        'answer' => [
                            'en' => 'Yes, you can update your account details at any time from your profile settings.',
                            'ar' => 'نعم، يمكنك تحديث بيانات حسابك في أي وقت من إعدادات الملف الشخصي.',
                        ],
                        'sort_order' => 2,
                    ],
                ],
            ],
            [
                'category' => ['slug' => 'billing', 'name' => ['en' => 'Billing', 'ar' => 'الفوترة'], 'sort_order' => 3],
                'faqs' => [
                    [
                        'question' => ['en' => 'How does billing work?', 'ar' => 'كيف تتم الفوترة؟'],
                        'answer' => [
                            'en' => 'Default placeholder answer describing the platform billing model.',
                            'ar' => 'إجابة افتراضية مؤقتة توضح نموذج الفوترة في المنصة.',
                        ],
                        'sort_order' => 1,
                    ],
                    [
                        'question' => ['en' => 'Can I cancel at any time?', 'ar' => 'هل يمكنني الإلغاء في أي وقت؟'],
                        'answer' => [
                            'en' => 'Default placeholder answer describing the cancellation policy.',
                            'ar' => 'إجابة افتراضية مؤقتة توضح سياسة الإلغاء.',
                        ],
                        'sort_order' => 2,
                    ],
                ],
            ],
        ];

        foreach ($faqData as $item) {
            $category = FaqCategory::updateOrCreate(
                ['slug' => $item['category']['slug']],
                array_merge($item['category'], ['status' => ContentStatus::Published])
            );

            foreach ($item['faqs'] as $faqItem) {
                Faq::updateOrCreate(
                    [
                        'faq_category_id' => $category->id,
                        'sort_order' => $faqItem['sort_order'],
                    ],
                    array_merge($faqItem, [
                        'faq_category_id' => $category->id,
                        'status' => ContentStatus::Published,
                    ])
                );
            }
        }
    }

    private function seedSettings(): void
    {
        $workingHours = $this->migrateLegacyContactSettings();

        $settings = [
            // ── General ──────────────────────────────────────────────────────
            ['key' => 'site_name', 'value' => 'Pulvent', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Platform display name'],
            ['key' => 'site_logo', 'value' => '', 'value_type' => SettingValueType::Image, 'group' => 'general', 'is_public' => true, 'description' => 'Site logo shown in the header and footer'],
            ['key' => 'site_tagline', 'value' => 'Technology. Creativity. Real Impact.', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Short tagline shown in browser tabs and metadata'],
            ['key' => 'contact_email', 'value' => 'mh3995945@gmail.com', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Primary contact email'],
            ['key' => 'support_email', 'value' => 'support@example.test', 'value_type' => SettingValueType::String, 'group' => 'general', 'is_public' => true, 'description' => 'Customer support email'],

            // ── Home ─────────────────────────────────────────────────────────
            ['key' => 'hero_title', 'value' => 'Welcome', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Main hero heading on the home page'],
            ['key' => 'hero_subtitle', 'value' => 'A starter platform ready for your content', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Hero subheading'],
            ['key' => 'hero_description', 'value' => 'Default placeholder description text. Replace it with your own product copy.', 'value_type' => SettingValueType::Text, 'group' => 'home', 'is_public' => true, 'description' => 'Supporting description text in the hero section'],
            ['key' => 'hero_primary_cta_text', 'value' => 'Get Started', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Primary call-to-action button label in the hero section'],
            ['key' => 'hero_secondary_cta_text', 'value' => 'Learn More', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Secondary CTA button label in the hero section'],
            ['key' => 'how_it_works_title', 'value' => 'How It Works', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Section heading for the how-it-works steps'],
            ['key' => 'features_title', 'value' => 'Features', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Section heading for the features cards'],
            ['key' => 'testimonials_title', 'value' => 'What Our Users Say', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Heading for the testimonials section'],
            ['key' => 'cta_banner_title', 'value' => 'Ready to Get Started?', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'CTA banner heading'],
            ['key' => 'cta_banner_description', 'value' => 'Default placeholder call-to-action copy. Replace it with your own.', 'value_type' => SettingValueType::Text, 'group' => 'home', 'is_public' => true, 'description' => 'Supporting text for the CTA banner'],
            ['key' => 'faq_title', 'value' => 'Frequently Asked Questions', 'value_type' => SettingValueType::String, 'group' => 'home', 'is_public' => true, 'description' => 'Heading for the FAQ section on the home page'],

            // ── Footer (design/Home Page.png site footer) ─────────────────────
            // Logo = the `site_logo` setting above; social icons = the social
            // group below; the "Solution" column lists the published Service
            // Categories (fetched from /services), so it needs only a heading.
            // Bilingual copy is stored as {"en","ar"} JSON — SettingResource
            // resolves it to the request locale.
            ['key' => 'footer_copyright', 'value' => 'Copyright © All rights reserved to Pulvent', 'value_type' => SettingValueType::String, 'group' => 'footer', 'is_public' => true, 'description' => 'Copyright notice displayed in the footer'],
            ['key' => 'footer_contact_email', 'value' => 'info@example.test', 'value_type' => SettingValueType::String, 'group' => 'footer', 'is_public' => true, 'description' => 'Contact email shown in the footer'],
            ['key' => 'footer_description', 'value' => json_encode(['en' => 'We combine technology, creativity, and expertise to deliver digital solutions that solve real challenges and create lasting value.', 'ar' => 'نجمع بين التقنية والإبداع والخبرة لتقديم حلول رقمية تحل تحديات حقيقية وتصنع قيمة دائمة.'], JSON_UNESCAPED_UNICODE), 'value_type' => SettingValueType::Json, 'group' => 'footer', 'is_public' => true, 'description' => 'Short paragraph under the logo in the footer, as {"en": "...", "ar": "..."}'],
            ['key' => 'footer_quick_links_title', 'value' => json_encode(['en' => 'Quick Links', 'ar' => 'روابط سريعة'], JSON_UNESCAPED_UNICODE), 'value_type' => SettingValueType::Json, 'group' => 'footer', 'is_public' => true, 'description' => 'Heading for the quick links column in the footer, as {"en": "...", "ar": "..."}'],
            ['key' => 'footer_quick_links', 'value' => json_encode([
                ['label' => ['en' => 'Home', 'ar' => 'الرئيسية'], 'url' => '/'],
                ['label' => ['en' => 'About Us', 'ar' => 'من نحن'], 'url' => '/about-us'],
                ['label' => ['en' => 'Services', 'ar' => 'الخدمات'], 'url' => '/services'],
                ['label' => ['en' => 'Our Work', 'ar' => 'أعمالنا'], 'url' => '/projects'],
                ['label' => ['en' => 'Careers', 'ar' => 'الوظائف'], 'url' => '/careers'],
                ['label' => ['en' => 'Contact Us', 'ar' => 'اتصل بنا'], 'url' => '/contact-us'],
            ], JSON_UNESCAPED_UNICODE), 'value_type' => SettingValueType::Json, 'group' => 'footer', 'is_public' => true, 'description' => 'Quick links column: a JSON list of {"label": {"en", "ar"}, "url"} entries in display order'],
            ['key' => 'footer_solutions_title', 'value' => json_encode(['en' => 'Solution', 'ar' => 'الحلول'], JSON_UNESCAPED_UNICODE), 'value_type' => SettingValueType::Json, 'group' => 'footer', 'is_public' => true, 'description' => 'Heading for the solutions column (lists the published service categories), as {"en": "...", "ar": "..."}'],
            ['key' => 'footer_customer_services_title', 'value' => 'Customer Services', 'value_type' => SettingValueType::String, 'group' => 'footer', 'is_public' => true, 'description' => 'Heading for the customer services column in the footer'],
            ['key' => 'footer_cta_title', 'value' => json_encode(['en' => "Let's Build Together", 'ar' => 'لنبنِ معًا'], JSON_UNESCAPED_UNICODE), 'value_type' => SettingValueType::Json, 'group' => 'footer', 'is_public' => true, 'description' => 'Heading of the call-to-action column in the footer, as {"en": "...", "ar": "..."}'],
            ['key' => 'footer_cta_description', 'value' => json_encode(['en' => "Have a project in mind? We'd love to hear from you.", 'ar' => 'لديك مشروع في بالك؟ يسعدنا أن نسمع منك.'], JSON_UNESCAPED_UNICODE), 'value_type' => SettingValueType::Json, 'group' => 'footer', 'is_public' => true, 'description' => 'Short text under the call-to-action heading in the footer, as {"en": "...", "ar": "..."}'],
            ['key' => 'footer_cta_button_text', 'value' => json_encode(['en' => "Let's Build", 'ar' => 'لنبدأ البناء'], JSON_UNESCAPED_UNICODE), 'value_type' => SettingValueType::Json, 'group' => 'footer', 'is_public' => true, 'description' => 'Label of the call-to-action button in the footer, as {"en": "...", "ar": "..."}'],
            ['key' => 'footer_cta_button_url', 'value' => '/contact-us', 'value_type' => SettingValueType::String, 'group' => 'footer', 'is_public' => true, 'description' => 'Page the footer call-to-action button opens (e.g. /contact-us)'],

            // ── Contact (design/contact us.png "Get In Touch" card) ────────────
            ['key' => 'contact_phones', 'value' => json_encode(['+20 120 252 252'], JSON_THROW_ON_ERROR), 'value_type' => SettingValueType::Json, 'group' => 'contact', 'is_public' => true, 'description' => 'Ordered phone numbers shown on the Contact Us page'],
            ['key' => 'contact_address', 'value' => '129 Othman Ibn Affan St., Al Nozha – Cairo - Egypt', 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Office address shown on the Contact Us page and map'],
            ['key' => 'contact_working_hours_from_day', 'value' => $workingHours['from_day'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'First working day of the weekly office schedule'],
            ['key' => 'contact_working_hours_to_day', 'value' => $workingHours['to_day'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Last working day of the weekly office schedule'],
            ['key' => 'contact_working_hours_from_time', 'value' => $workingHours['from_time'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Office opening time in HH:MM format'],
            ['key' => 'contact_working_hours_to_time', 'value' => $workingHours['to_time'], 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Office closing time in HH:MM format'],
            ['key' => 'contact_map_url', 'value' => '', 'value_type' => SettingValueType::String, 'group' => 'contact', 'is_public' => true, 'description' => 'Google Maps link for the office location'],

            // ── Booking (design/Booking Call.png "Select Date and Time") ───────
            ['key' => 'booking_working_days', 'value' => '0,1,2,3,4', 'value_type' => SettingValueType::String, 'group' => 'booking', 'is_public' => true, 'description' => 'Working days for booking calls, 0=Sunday..6=Saturday, comma-separated'],
            ['key' => 'booking_start_time', 'value' => '10:00', 'value_type' => SettingValueType::String, 'group' => 'booking', 'is_public' => true, 'description' => 'Earliest bookable time each working day'],
            ['key' => 'booking_end_time', 'value' => '21:00', 'value_type' => SettingValueType::String, 'group' => 'booking', 'is_public' => true, 'description' => 'Latest bookable slot start time each working day'],
            ['key' => 'booking_slot_interval_minutes', 'value' => '60', 'value_type' => SettingValueType::String, 'group' => 'booking', 'is_public' => true, 'description' => 'Minutes between each offered booking slot'],
            ['key' => 'booking_meeting_duration_minutes', 'value' => '30', 'value_type' => SettingValueType::String, 'group' => 'booking', 'is_public' => true, 'description' => 'How long each booked meeting occupies'],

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
