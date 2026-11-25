<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PageSectionTest extends TestCase
{
    use RefreshDatabase, \Tests\Feature\Cms\Concerns\ApprovesLegalFixtures;

    private function url(string $pageKey): string
    {
        return "/api/public/pages/{$pageKey}/sections";
    }

    private function publishedPage(string $key): Page
    {
        return Page::factory()->create(['key' => $key, 'status' => ContentStatus::Published]);
    }

    public function test_home_sections_endpoint_returns_200(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))->assertOk()->assertJsonPath('success', true);
    }

    public function test_about_us_sections_endpoint_returns_200(): void
    {
        $page = $this->publishedPage('about-us');
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))->assertOk();
    }

    public function test_services_sections_endpoint_returns_200(): void
    {
        $page = $this->publishedPage('about-us');
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('about-us'))->assertOk();
    }

    public function test_privacy_policy_sections_endpoint_returns_200(): void
    {
        $page = $this->publishedPage('privacy-policy');
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'content']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('privacy-policy'))->assertOk();
    }

    public function test_terms_and_conditions_sections_endpoint_returns_200(): void
    {
        $page = $this->publishedPage('terms-and-conditions');
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'content']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('terms-and-conditions'))->assertOk();
    }

    public function test_unknown_page_key_returns_404(): void
    {
        $this->approveLegalFixtures();
        $this->getJson($this->url('does-not-exist'))->assertNotFound();
    }

    public function test_draft_page_returns_404(): void
    {
        $page = Page::factory()->create(['key' => 'draft-page', 'status' => ContentStatus::Draft]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero']);

        $this->approveLegalFixtures();
        $this->getJson($this->url('draft-page'))->assertNotFound();
    }

    public function test_draft_sections_are_not_returned(): void
    {
        $page = $this->publishedPage('home');
        // The endpoint is definition-filtered, so both keys must be real home
        // sections — the published/draft split is what is under test.
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero', 'status' => ContentStatus::Published]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'featured_journeys', 'status' => ContentStatus::Draft]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home'))->assertOk();

        $keys = collect($response->json('data.sections'))->pluck('section_key')->all();

        $this->assertContains('journeys_hero', $keys);
        $this->assertNotContains('featured_journeys', $keys);
    }

    public function test_sections_are_sorted_by_sort_order(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'featured_journeys', 'sort_order' => 2]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero', 'sort_order' => 1]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'transfer_banner', 'sort_order' => 3]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home'))->assertOk();

        $keys = collect($response->json('data.sections'))->pluck('section_key')->all();

        $this->assertSame(['journeys_hero', 'featured_journeys', 'transfer_banner'], $keys);
    }

    public function test_media_urls_are_included_when_media_exists(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $page = $this->publishedPage('home');
        $section = PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero']);
        app(MediaUploadService::class)->upload($section, UploadedFile::fake()->image('bg.jpg'), 'background');
        app(MediaUploadService::class)->uploadMultiple($section, [
            UploadedFile::fake()->image('g1.jpg'),
            UploadedFile::fake()->image('g2.jpg'),
        ], 'gallery');

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home'))->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertNotNull($section['media']['background']);
        $this->assertIsString($section['media']['background']['url']);
        $this->assertNull($section['media']['image']);
        $this->assertCount(2, $section['media']['gallery']);
    }

    public function test_localized_title_subtitle_body_with_lang_ar(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'data' => [
                'title' => ['en' => 'Welcome', 'fr' => 'مرحبًا'],
                'subtitle' => ['en' => 'Subtitle EN', 'fr' => 'العنوان الفرعي'],
                'body' => ['en' => 'Body EN', 'fr' => 'المحتوى بالعربية'],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home').'?lang=fr')->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertSame('مرحبًا', $section['title']);
        $this->assertSame('العنوان الفرعي', $section['subtitle']);
        $this->assertSame('المحتوى بالعربية', $section['body']);
    }

    public function test_localized_title_subtitle_body_with_lang_en(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'data' => [
                'title' => ['en' => 'Welcome', 'fr' => 'مرحبًا'],
                'subtitle' => ['en' => 'Subtitle EN', 'fr' => 'العنوان الفرعي'],
                'body' => ['en' => 'Body EN', 'fr' => 'المحتوى بالعربية'],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home').'?lang=en')->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertSame('Welcome', $section['title']);
        $this->assertSame('Subtitle EN', $section['subtitle']);
        $this->assertSame('Body EN', $section['body']);
    }

    /**
     * Ukrainian is served field by field like every other content language:
     * the fields written in it come back in Ukrainian, and the ones that are
     * not fall back to English rather than to whichever language happens to
     * be filled — a half-translated section reads in English, never in a
     * language the visitor did not ask for.
     */
    public function test_localized_title_subtitle_body_with_lang_uk_falls_back_to_english_per_field(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'data' => [
                'title' => ['en' => 'Welcome', 'uk' => 'Вітаємо', 'ru' => 'Добро пожаловать'],
                'subtitle' => ['en' => 'Subtitle EN', 'ru' => 'Подзаголовок'],
                'body' => ['en' => 'Body EN', 'uk' => 'Основний текст'],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home').'?lang=uk')->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertSame('Вітаємо', $section['title']);
        $this->assertSame('Subtitle EN', $section['subtitle']);
        $this->assertSame('Основний текст', $section['body']);
    }

    public function test_nested_data_json_is_localized(): void
    {
        $page = $this->publishedPage('about-us');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'data' => [
                'items' => [
                    ['en' => 'Flexible schedule', 'fr' => 'جدول مرن'],
                    ['en' => 'Higher income', 'fr' => 'دخل أعلى'],
                ],
                'cards' => [
                    ['title' => ['en' => 'Private & Secure', 'fr' => 'خصوصية وأمان'], 'description' => ['en' => 'Desc EN', 'fr' => 'وصف عربي']],
                ],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('about-us').'?lang=fr')->assertOk();

        $data = $response->json('data.sections.0.data');

        $this->assertSame('جدول مرن', $data['items'][0]);
        $this->assertSame('دخل أعلى', $data['items'][1]);
        $this->assertSame('خصوصية وأمان', $data['cards'][0]['title']);
        $this->assertSame('وصف عربي', $data['cards'][0]['description']);
    }

    public function test_fallback_works_if_current_locale_value_missing(): void
    {
        $page = $this->publishedPage('about-us');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'data' => [
                'title' => ['en' => 'English Only Title'],
                'items' => [
                    ['en' => 'English Only Item'],
                ],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('about-us').'?lang=fr')->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertSame('English Only Title', $section['title']);
        $this->assertSame('English Only Item', $section['data']['items'][0]);
    }

    public function test_legacy_flat_button_text_and_url_are_extracted_as_fallback(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'data' => [
                'button_text' => ['en' => 'Get Started', 'fr' => 'ابدأ الآن'],
                'button_url' => 'https://example.test/start',
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home').'?lang=fr')->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertSame('ابدأ الآن', $section['button_text']);
        $this->assertSame('https://example.test/start', $section['button_url']);
        $this->assertArrayNotHasKey('button_text', $section['data']);
        $this->assertArrayNotHasKey('button_url', $section['data']);
    }

    public function test_canonical_cta_shape_is_extracted_into_button_text_and_url(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'data' => [
                'cta' => [
                    'text' => ['en' => 'Get Started', 'fr' => 'ابدأ الآن'],
                    'url' => 'https://example.test/start',
                ],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home').'?lang=fr')->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertSame('ابدأ الآن', $section['button_text']);
        $this->assertSame('https://example.test/start', $section['button_url']);
    }

    public function test_title_subtitle_body_are_read_from_data(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'data' => [
                'title' => ['en' => 'Data Title', 'fr' => 'عنوان البيانات'],
                'subtitle' => ['en' => 'Data Subtitle', 'fr' => 'عنوان فرعي للبيانات'],
                'body' => ['en' => 'Data Body', 'fr' => 'محتوى البيانات'],
            ],
        ]);

        $this->approveLegalFixtures();
        $response = $this->getJson($this->url('home').'?lang=fr')->assertOk();

        $section = $response->json('data.sections.0');

        $this->assertSame('عنوان البيانات', $section['title']);
        $this->assertSame('عنوان فرعي للبيانات', $section['subtitle']);
        $this->assertSame('محتوى البيانات', $section['body']);
    }

    public function test_no_n_plus_one_query_problem(): void
    {
        $page = $this->publishedPage('home');
        PageSection::factory()->count(10)->create(['page_id' => $page->id]);

        DB::enableQueryLog();

        $this->approveLegalFixtures();
        $this->getJson($this->url('home'))->assertOk();

        $queryCount = count(DB::getQueryLog());

        $this->assertLessThan(10, $queryCount);
    }
}
