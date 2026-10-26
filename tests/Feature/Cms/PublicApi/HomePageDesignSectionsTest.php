<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use Database\Seeders\CmsSeeder;
use Database\Seeders\HomeSeeder;
use Database\Seeders\JourneysPageSeeder;
use Database\Seeders\PageSectionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * GET /api/public/pages/home for the home page the frontend renders
 * (vtravel-design/pages/index.vue): the journeys hero, the featured row,
 * the "why travel with us" cards, the destinations heading and the transfer
 * banner.
 *
 * Pins which section_key each block is, that every block is non-empty
 * straight after seeding, and that the journeys and destinations themselves
 * are never copied into the CMS — the page's sections carry only the words
 * around them.
 */
class HomePageDesignSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/home';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(JourneysPageSeeder::class);
        $this->seed(HomeSeeder::class);
    }

    /** @return array<string, mixed> The section payload for one section_key. */
    private function section(string $key, string $locale = 'en'): array
    {
        $response = $this->getJson(self::URL.'?lang='.$locale)->assertOk();

        $section = collect($response->json('data.sections'))->firstWhere('section_key', $key);

        $this->assertNotNull($section, "Section '{$key}' is missing from the Home response.");

        return $section;
    }

    private function homeSectionModel(string $key): PageSection
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $key)->firstOrFail();
    }

    // ── Section map ────────────────────────────────────────────────────────

    public function test_every_block_the_page_renders_is_present_in_design_order(): void
    {
        $sections = collect($this->getJson(self::URL)->assertOk()->json('data.sections'));

        $this->assertSame([
            'journeys_hero', 'featured_journeys', 'why_travel', 'popular_destinations', 'transfer_banner',
        ], $sections->pluck('section_key')->all());

        $this->assertSame(
            $sections->pluck('sort_order')->unique()->count(),
            $sections->count(),
            'Home sections must not share a sort_order.',
        );
    }

    public function test_the_starter_kits_own_home_sections_are_no_longer_published(): void
    {
        // Their rows stay in the database with their content; they are simply
        // not part of this design any more, so nothing serves them.
        $page = Page::query()->where('key', 'home')->firstOrFail();

        $starter = PageSection::query()
            ->where('page_id', $page->id)
            ->whereIn('section_key', ['hero', 'partners', 'working_process', 'testimonials', 'get_in_touch'])
            ->get();

        foreach ($starter as $section) {
            $this->assertSame(ContentStatus::Archived, $section->status);
        }

        $keys = collect($this->getJson(self::URL)->assertOk()->json('data.sections'))->pluck('section_key');

        $this->assertFalse($keys->contains('hero'));
        $this->assertFalse($keys->contains('get_in_touch'));
    }

    // ── Editorial copy ─────────────────────────────────────────────────────

    public function test_the_hero_serves_its_copy_in_each_content_language(): void
    {
        $expected = [
            'en' => 'Journeys across Egypt',
            'fr' => 'Voyages à travers l’Égypte',
            'de' => 'Reisen durch Ägypten',
            'ru' => 'Путешествия по Египту',
            'zh' => '埃及深度旅程',
        ];

        foreach ($expected as $locale => $title) {
            $hero = $this->section('journeys_hero', $locale);

            $this->assertSame($title, $hero['title']);
            $this->assertNotEmpty($hero['subtitle']);
            $this->assertNotEmpty($hero['body']);
            $this->assertNotEmpty($hero['sub_body']);
            $this->assertNotEmpty($hero['data']['image_alt']);
        }
    }

    public function test_the_why_travel_cards_are_rows_with_their_own_icon(): void
    {
        $section = $this->section('why_travel', 'zh');

        $this->assertSame('为什么选择我们', $section['title']);
        $this->assertCount(4, $section['items']);
        $this->assertSame(['people', 'map', 'calendar', 'headset'], array_column($section['items'], 'icon'));
        $this->assertSame('私密而专属', $section['items'][0]['title']);
    }

    public function test_the_transfer_banner_carries_its_words_photo_and_button_label(): void
    {
        $banner = $this->section('transfer_banner', 'fr');

        $this->assertSame('Transferts privés', $banner['subtitle']);
        $this->assertNotEmpty($banner['title']);
        $this->assertNotEmpty($banner['body']);
        $this->assertNotEmpty($banner['data']['cta_text']);
        $this->assertNotEmpty($banner['data']['image_alt']);
        // The real project photo, seeded from database/seeders/assets/pages.
        $this->assertStringContainsString('hero-transfer-van', $banner['media']['image']['url']);
    }

    public function test_a_missing_translation_falls_back_to_english(): void
    {
        $hero = $this->homeSectionModel('journeys_hero');
        $data = $hero->data;
        $data['title']['zh'] = '';
        unset($data['body']['zh']);
        $hero->update(['data' => $data]);

        $section = $this->section('journeys_hero', 'zh');

        $this->assertSame('Journeys across Egypt', $section['title']);
        $this->assertSame('Timeless places. Personal pace.', $section['body']);
    }

    public function test_an_unpublished_section_is_not_served(): void
    {
        $this->homeSectionModel('transfer_banner')->update(['status' => ContentStatus::Draft]);

        $keys = collect($this->getJson(self::URL)->assertOk()->json('data.sections'))->pluck('section_key');

        $this->assertFalse($keys->contains('transfer_banner'));
    }
}
