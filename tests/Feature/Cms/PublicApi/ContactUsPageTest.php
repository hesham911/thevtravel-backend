<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\SettingValueType;
use App\Http\Resources\Api\Public\PageSectionResource;
use App\Models\Page;
use App\Models\Setting;
use Database\Seeders\CmsSeeder;
use Database\Seeders\ContactUsSeeder;
use Database\Seeders\PageSectionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ContactUsPageTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/contact-us';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(ContactUsSeeder::class);
    }

    /** @return array<string, mixed> */
    private function section(string $key, string $locale = 'en'): array
    {
        $sections = $this->getJson(self::URL.'?lang='.$locale)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('data.sections');

        $section = collect($sections)->firstWhere('section_key', $key);
        $this->assertNotNull($section, "Missing Contact Us section: {$key}");

        return $section;
    }

    public function test_returns_complete_localized_contact_page_from_the_generic_endpoint(): void
    {
        $hero = $this->section('hero');
        $contact = $this->section('get_in_touch');

        $this->assertSame("Let's Build Something", $hero['title']);
        $this->assertSame('Amazing Together', $hero['subtitle']);
        $this->assertStringStartsWith('Have an idea', $hero['body']);
        $this->assertSame('Get In Touch', $contact['title']);
        $this->assertSame(['+20 120 252 252'], $contact['data']['phones']);
        $this->assertSame('mh3995945@gmail.com', $contact['data']['email']);
        $this->assertStringStartsWith('129 Othman', $contact['data']['address']);
        $this->assertSame([
            'from_day' => 'sunday',
            'to_day' => 'thursday',
            'from_time' => '09:00 AM',
            'to_time' => '10:00 PM',
        ], $contact['data']['working_hours']);
        $this->assertSame([], $contact['data']['social_media']);
        $this->assertSame(30.092, $contact['data']['latitude']);
        $this->assertSame(31.3372, $contact['data']['longitude']);

        $arabicHero = $this->section('hero', 'ar');
        $this->assertSame('لنبنِ شيئًا', $arabicHero['title']);
        $this->assertSame('رائعًا معًا', $arabicHero['subtitle']);
        $this->assertStringStartsWith('عندك فكرة', $arabicHero['body']);
    }

    public function test_multiple_phones_and_only_non_empty_social_links_are_returned_in_order(): void
    {
        Setting::query()->where('key', 'contact_phones')->update([
            'value' => json_encode(['+20 111 111 1111', '+20 222 222 2222'], JSON_THROW_ON_ERROR),
        ]);
        Setting::query()->where('key', 'social_instagram')->update(['value' => 'https://instagram.com/example']);

        $data = $this->section('get_in_touch')['data'];

        $this->assertSame(['+20 111 111 1111', '+20 222 222 2222'], $data['phones']);
        $this->assertSame([
            ['platform' => 'instagram', 'url' => 'https://instagram.com/example'],
        ], $data['social_media']);
    }

    public function test_settings_and_coordinate_edits_are_reflected_by_contact_us_and_home(): void
    {
        Setting::query()->where('key', 'contact_email')->update(['value' => 'hello@example.com']);
        Setting::query()->where('key', 'contact_working_hours_from_time')->update(['value' => '08:30']);

        $page = Page::query()->where('key', 'contact-us')->firstOrFail();
        $section = $page->sections()->where('section_key', 'get_in_touch')->firstOrFail();
        $section->update(['data' => [...$section->data, 'latitude' => 31.2001, 'longitude' => 29.9187]]);

        $contact = $this->section('get_in_touch')['data'];
        $this->assertSame('hello@example.com', $contact['email']);
        $this->assertSame('08:30 AM', $contact['working_hours']['from_time']);
        $this->assertSame(31.2001, $contact['latitude']);

        $home = Page::query()->where('key', 'home')->firstOrFail();
        $homeSection = $home->sections()->where('section_key', 'get_in_touch')->firstOrFail();
        $homeSection->setRelation('page', $home);
        $payload = (new PageSectionResource($homeSection))->toArray(request());

        $this->assertSame('hello@example.com', $payload['data']['email']);
        $this->assertSame(31.2001, $payload['data']['latitude']);
    }

    public function test_seed_rerun_preserves_editorial_and_settings_edits(): void
    {
        $page = Page::query()->where('key', 'contact-us')->firstOrFail();
        $hero = $page->sections()->where('section_key', 'hero')->firstOrFail();
        $hero->update(['data' => [...$hero->data, 'title' => ['en' => 'Custom title', 'ar' => 'عنوان مخصص']]]);
        $getInTouch = $page->sections()->where('section_key', 'get_in_touch')->firstOrFail();
        $getInTouch->update(['data' => [...$getInTouch->data, 'latitude' => 25.2048, 'longitude' => 55.2708]]);
        Setting::query()->where('key', 'contact_address')->update(['value' => 'Custom address']);

        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(ContactUsSeeder::class);

        $this->assertSame('Custom title', $this->section('hero')['title']);
        $contactData = $this->section('get_in_touch')['data'];
        $this->assertSame('Custom address', $contactData['address']);
        $this->assertSame(25.2048, $contactData['latitude']);
        $this->assertSame(55.2708, $contactData['longitude']);
        $this->assertSame(1, Setting::query()->where('key', 'contact_phones')->count());
        $this->assertSame(0, Setting::query()->where('key', 'contact_phone')->count());
    }

    // ── Bilingual office address ───────────────────────────────────────────

    private function contactInfo(string $locale): array
    {
        return $this->getJson('/api/contact?lang='.$locale)->assertOk()->json('data.info');
    }

    public function test_office_address_is_served_in_the_request_locale(): void
    {
        Setting::query()->where('key', 'contact_address')->firstOrFail()->update([
            'value' => json_encode(['en' => '10 Downing St., London', 'ar' => '10 شارع داونينج، لندن'], JSON_UNESCAPED_UNICODE),
            'value_type' => SettingValueType::Json,
        ]);

        $this->assertSame('10 Downing St., London', $this->section('get_in_touch', 'en')['data']['address']);
        $this->assertSame('10 شارع داونينج، لندن', $this->section('get_in_touch', 'ar')['data']['address']);
        $this->assertSame('10 Downing St., London', $this->contactInfo('en')['address']);
        $this->assertSame('10 شارع داونينج، لندن', $this->contactInfo('ar')['address']);
    }

    public function test_plain_string_address_is_the_english_address_and_arabic_falls_back_to_it(): void
    {
        // A production row from before the key became bilingual (String type, plain value).
        Setting::query()->where('key', 'contact_address')->firstOrFail()->update(['value' => 'Legacy plain address']);

        $this->assertSame('Legacy plain address', $this->contactInfo('en')['address']);
        $this->assertSame('Legacy plain address', $this->contactInfo('ar')['address']);
    }

    public function test_blank_arabic_address_falls_back_to_the_english_one(): void
    {
        Setting::query()->where('key', 'contact_address')->firstOrFail()->update([
            'value' => json_encode(['en' => 'English only', 'ar' => null]),
            'value_type' => SettingValueType::Json,
        ]);

        $this->assertSame('English only', $this->contactInfo('ar')['address']);
    }

    public function test_contact_page_address_is_a_plain_string_per_locale_and_arabic_falls_back_to_english(): void
    {
        $address = Setting::query()->where('key', 'contact_address')->firstOrFail();

        foreach ([
            'bilingual' => [json_encode(['en' => 'English address', 'ar' => 'العنوان العربي'], JSON_UNESCAPED_UNICODE), 'English address', 'العنوان العربي'],
            'null arabic' => [json_encode(['en' => 'English address', 'ar' => null]), 'English address', 'English address'],
            'empty arabic' => [json_encode(['en' => 'English address', 'ar' => '']), 'English address', 'English address'],
        ] as $case => [$stored, $english, $arabic]) {
            $address->update(['value' => $stored, 'value_type' => SettingValueType::Json]);

            $englishAddress = $this->section('get_in_touch', 'en')['data']['address'];
            $arabicAddress = $this->section('get_in_touch', 'ar')['data']['address'];

            $this->assertIsString($englishAddress, "{$case} (en)");
            $this->assertIsString($arabicAddress, "{$case} (ar)");
            $this->assertSame($english, $englishAddress, "{$case} (en)");
            $this->assertSame($arabic, $arabicAddress, "{$case} (ar)");
            $this->assertSame($stored, $address->fresh()->value, "{$case} stored value");
        }

        // A production row from before the key became bilingual (String type, plain value).
        $address->update(['value' => 'Legacy plain address', 'value_type' => SettingValueType::String]);

        $this->assertSame('Legacy plain address', $this->section('get_in_touch', 'en')['data']['address']);
        $this->assertSame('Legacy plain address', $this->section('get_in_touch', 'ar')['data']['address']);
    }

    // ── 12-hour working hours ──────────────────────────────────────────────

    public function test_working_hours_are_presented_in_twelve_hour_format_without_changing_the_stored_value(): void
    {
        $fromTime = Setting::query()->where('key', 'contact_working_hours_from_time')->firstOrFail();
        $toTime = Setting::query()->where('key', 'contact_working_hours_to_time')->firstOrFail();

        foreach ([
            ['09:00', '09:00 AM', '09:00 ص'],
            ['12:00', '12:00 PM', '12:00 م'],
            ['13:00', '01:00 PM', '01:00 م'],
            ['22:00', '10:00 PM', '10:00 م'],
            ['00:00', '12:00 AM', '12:00 ص'],
        ] as [$stored, $english, $arabic]) {
            $fromTime->update(['value' => $stored]);
            $toTime->update(['value' => $stored]);

            $englishHours = $this->contactInfo('en')['working_hours'];
            $arabicHours = $this->contactInfo('ar')['working_hours'];

            $this->assertSame($english, $englishHours['from_time'], "from_time {$stored} (en)");
            $this->assertSame($english, $englishHours['to_time'], "to_time {$stored} (en)");
            $this->assertSame($arabic, $arabicHours['from_time'], "from_time {$stored} (ar)");
            $this->assertSame($arabic, $arabicHours['to_time'], "to_time {$stored} (ar)");

            // Day selection is untouched and the row still holds 24-hour HH:MM.
            $this->assertSame('sunday', $englishHours['from_day']);
            $this->assertSame('thursday', $englishHours['to_day']);
            $this->assertSame($stored, $fromTime->fresh()->value);
            $this->assertSame($stored, $toTime->fresh()->value);
        }
    }

    public function test_page_section_working_hours_use_the_same_twelve_hour_format(): void
    {
        $hours = $this->section('get_in_touch', 'ar')['data']['working_hours'];

        $this->assertSame('09:00 ص', $hours['from_time']);
        $this->assertSame('10:00 م', $hours['to_time']);
    }

    // ── Localized working-hours weekdays ───────────────────────────────────

    public function test_english_working_hours_keep_raw_weekday_keys_and_english_meridiem(): void
    {
        $this->assertSame([
            'from_day' => 'sunday',
            'to_day' => 'thursday',
            'from_time' => '09:00 AM',
            'to_time' => '10:00 PM',
        ], $this->section('get_in_touch', 'en')['data']['working_hours']);
    }

    public function test_arabic_working_hours_localize_weekdays_and_meridiem_with_the_same_shape(): void
    {
        $this->assertSame([
            'from_day' => 'الأحد',
            'to_day' => 'الخميس',
            'from_time' => '09:00 ص',
            'to_time' => '10:00 م',
        ], $this->section('get_in_touch', 'ar')['data']['working_hours']);
    }

    public function test_every_weekday_is_translated_for_arabic_and_passed_through_for_english(): void
    {
        $fromDay = Setting::query()->where('key', 'contact_working_hours_from_day')->firstOrFail();

        foreach ([
            'sunday' => 'الأحد',
            'monday' => 'الاثنين',
            'tuesday' => 'الثلاثاء',
            'wednesday' => 'الأربعاء',
            'thursday' => 'الخميس',
            'friday' => 'الجمعة',
            'saturday' => 'السبت',
        ] as $stored => $arabic) {
            $fromDay->update(['value' => $stored]);

            $this->assertSame($stored, $this->section('get_in_touch', 'en')['data']['working_hours']['from_day']);
            $this->assertSame($arabic, $this->section('get_in_touch', 'ar')['data']['working_hours']['from_day']);
        }
    }

    public function test_weekday_localization_does_not_modify_the_stored_values(): void
    {
        $this->section('get_in_touch', 'ar');
        $this->section('get_in_touch', 'en');

        $this->assertSame('sunday', Setting::query()->where('key', 'contact_working_hours_from_day')->value('value'));
        $this->assertSame('thursday', Setting::query()->where('key', 'contact_working_hours_to_day')->value('value'));
        $this->assertSame('09:00', Setting::query()->where('key', 'contact_working_hours_from_time')->value('value'));
        $this->assertSame('22:00', Setting::query()->where('key', 'contact_working_hours_to_time')->value('value'));
    }

    public function test_weekday_without_a_translation_is_passed_through_in_arabic(): void
    {
        Setting::query()->where('key', 'contact_working_hours_from_day')->firstOrFail()->update(['value' => 'weekdays']);

        $this->assertSame('weekdays', $this->section('get_in_touch', 'ar')['data']['working_hours']['from_day']);
    }

    public function test_contact_info_endpoint_shares_the_localized_weekdays(): void
    {
        $this->assertSame('sunday', $this->contactInfo('en')['working_hours']['from_day']);
        $this->assertSame('الأحد', $this->contactInfo('ar')['working_hours']['from_day']);
        $this->assertSame('الخميس', $this->contactInfo('ar')['working_hours']['to_day']);
    }

    public function test_unparseable_working_hour_is_passed_through(): void
    {
        Setting::query()->where('key', 'contact_working_hours_from_time')->firstOrFail()->update(['value' => 'by appointment']);

        $this->assertSame('by appointment', $this->contactInfo('en')['working_hours']['from_time']);
    }

    public function test_contact_page_uses_one_settings_query(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson(self::URL)->assertOk();

        $settingsQueries = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn (string $query): bool => str_contains($query, 'from `settings`') || str_contains($query, 'from "settings"'));
        DB::disableQueryLog();

        $this->assertCount(1, $settingsQueries);
    }
}
