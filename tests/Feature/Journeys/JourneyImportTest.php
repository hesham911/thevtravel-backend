<?php

namespace Tests\Feature\Journeys;

use App\Enums\ContentStatus;
use App\Enums\JourneyContentGroup;
use App\Models\Destination;
use App\Models\Interest;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use App\Models\JourneyGalleryImage;
use App\Models\JourneyRelatedLink;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\JourneySeeder;
use Database\Seeders\JourneysPageSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The initial import: the catalogue the site already publishes, its real
 * photos, and the editorial copy around it — in the five content languages.
 *
 * What is actually at stake on a re-run is that an administrator's work
 * survives it: edited text, replaced photos, a reordered list, a journey
 * taken off the home page. Each of those is pinned below.
 */
class JourneyImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(JourneysPageSeeder::class);
        $this->seed(JourneySeeder::class);
    }

    private function luxor(): Journey
    {
        return Journey::query()->where('slug', 'luxor-west-bank-at-dawn')->firstOrFail();
    }

    // ── What is imported ───────────────────────────────────────────────────

    public function test_the_whole_published_catalogue_is_imported(): void
    {
        $this->assertSame(37, Journey::query()->count());
        $this->assertSame(12, Destination::query()->count());
        $this->assertSame(6, Interest::query()->count());
        $this->assertSame(37, Journey::query()->published()->count());
    }

    public function test_every_journey_carries_a_real_photo_rather_than_a_placeholder_url(): void
    {
        foreach (Journey::query()->get() as $journey) {
            $media = $journey->getFirstMedia('cover');

            $this->assertNotNull($media, "{$journey->slug} has no cover photo.");
            $this->assertSame('image/png', $media->mime_type);
            $this->assertGreaterThan(0, $media->size);
        }
    }

    public function test_every_journey_is_written_in_all_five_content_languages(): void
    {
        foreach (Journey::query()->get() as $journey) {
            foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
                $this->assertNotEmpty(
                    $journey->getTranslation('title', $locale, false),
                    "{$journey->slug} has no {$locale} title.",
                );
                $this->assertNotEmpty(
                    $journey->getTranslation('short_description', $locale, false),
                    "{$journey->slug} has no {$locale} description.",
                );
            }
        }
    }

    public function test_the_one_journey_the_fixtures_describe_in_full_gets_its_whole_detail_page(): void
    {
        $luxor = $this->luxor();

        $this->assertCount(4, $luxor->features);
        $this->assertCount(5, $luxor->itineraryStops);
        $this->assertCount(5, $luxor->includedItems);
        $this->assertCount(6, $luxor->goodToKnowItems);
        $this->assertCount(8, $luxor->galleryImages);
        $this->assertSame('07:00', $luxor->itineraryStops->first()->time_label);
        $this->assertSame(['en'], $luxor->guide_languages);
        $this->assertSame('3200.00', $luxor->base_adult_price);
        $this->assertNotNull($luxor->getFirstMedia('itinerary_poster'));

        foreach ($luxor->galleryImages as $photo) {
            $this->assertNotNull($photo->getFirstMedia('image'));
            $this->assertNotEmpty($photo->getTranslation('alt', 'zh', false));
        }
    }

    /**
     * The fixtures describe the rest of the catalogue with a title, a price
     * and one line of description. Nothing fills in the itinerary or the
     * practical information they do not have.
     */
    public function test_a_catalogue_entry_gets_no_invented_itinerary_or_practical_information(): void
    {
        $journey = Journey::query()->where('slug', 'karnak-by-night')->firstOrFail();

        $this->assertFalse($journey->hasDetailContent());
        $this->assertCount(0, $journey->itineraryStops);
        $this->assertCount(0, $journey->includedItems);
        $this->assertCount(0, $journey->goodToKnowItems);
        $this->assertCount(0, $journey->galleryImages);
        $this->assertNotEmpty($journey->getTranslation('short_description', 'en'));
    }

    public function test_the_home_page_features_the_first_three_journeys_in_order(): void
    {
        $featured = Journey::query()->published()->featured()->get();

        $this->assertSame(
            ['luxor-west-bank-at-dawn', 'luxor-highlights', 'abu-simbel-day-tour'],
            $featured->pluck('slug')->all(),
        );
    }

    public function test_the_home_page_destination_cards_are_destinations_with_their_own_photos(): void
    {
        $cards = Destination::query()->published()->featuredOnHome()->get();

        $this->assertSame(['luxor', 'cairo', 'aswan'], $cards->pluck('slug')->all());

        foreach ($cards as $card) {
            $this->assertNotNull($card->getFirstMedia('image'));
            $this->assertNotEmpty($card->getTranslation('image_alt', 'ru', false));
        }
    }

    public function test_every_journey_is_given_the_sites_own_list_of_recommendations_minus_itself(): void
    {
        $journey = Journey::query()->where('slug', 'valley-of-the-kings')->firstOrFail();

        $related = $journey->relatedJourneys->pluck('slug');

        $this->assertNotContains('valley-of-the-kings', $related);
        $this->assertSame([1, 2, 3, 4], $journey->relatedLinks()->pluck('sort_order')->all());
    }

    // ── The editorial copy around it ───────────────────────────────────────

    public function test_the_journeys_page_is_seeded_with_its_hero_and_seo_in_five_languages(): void
    {
        $page = Page::query()->where('key', 'journeys')->firstOrFail();
        $hero = PageSection::query()->where('page_id', $page->id)->where('section_key', 'hero')->firstOrFail();

        $this->assertSame('/journeys', $page->getTranslation('public_path', 'en'));
        $this->assertSame('全部旅程 | TheVTravel', $page->getTranslation('meta_title', 'zh'));

        foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
            $this->assertNotEmpty($hero->data['title'][$locale] ?? null);
            $this->assertNotEmpty($hero->data['body'][$locale] ?? null);
            $this->assertNotEmpty($hero->data['image_alt'][$locale] ?? null);
        }
    }

    public function test_the_home_pages_journey_sections_are_seeded_without_disturbing_the_others(): void
    {
        $sections = $this->apiSections('home');

        foreach (['journeys_hero', 'featured_journeys', 'why_travel', 'popular_destinations'] as $key) {
            $this->assertArrayHasKey($key, $sections, "The home page has no {$key} section.");
        }

        $this->assertCount(4, $sections['why_travel']['items']);
        $this->assertSame(['people', 'map', 'calendar', 'headset'], array_column($sections['why_travel']['items'], 'icon'));

        // The starter kit's own home sections are no longer part of this
        // design, so nothing serves them.
        $this->assertArrayNotHasKey('hero', $sections);
        $this->assertArrayNotHasKey('get_in_touch', $sections);
    }

    public function test_the_catalogue_copy_is_served_in_each_content_language(): void
    {
        $expected = [
            'en' => 'All Journeys',
            'fr' => 'Tous les voyages',
            'de' => 'Alle Reisen',
            'ru' => 'Все путешествия',
            'zh' => '全部旅程',
        ];

        foreach ($expected as $locale => $title) {
            $this->assertSame($title, $this->apiSections('journeys', $locale)['hero']['title']);
        }
    }

    // ── Re-running it ──────────────────────────────────────────────────────

    public function test_re_running_the_import_changes_nothing(): void
    {
        $counts = fn (): array => [
            Journey::query()->count(),
            JourneyContentItem::query()->count(),
            JourneyGalleryImage::query()->count(),
            JourneyRelatedLink::query()->count(),
            Destination::query()->count(),
            $this->luxor()->getMedia('cover')->count(),
        ];

        $before = $counts();

        $this->seed(JourneySeeder::class);
        $this->seed(JourneysPageSeeder::class);

        $this->assertSame($before, $counts());
    }

    public function test_re_running_the_import_keeps_every_administrator_edit(): void
    {
        $journey = $this->luxor();
        $journey->setTranslation('title', 'en', 'Luxor at first light');
        $journey->base_adult_price = '4100.00';
        $journey->is_featured = false;
        $journey->status = ContentStatus::Draft;
        $journey->save();

        $stop = $journey->itineraryStops()->first();
        $stop->setTranslation('title', 'en', 'Hotel pick-up');
        $stop->icon = 'crown';
        $stop->save();

        $this->seed(JourneySeeder::class);

        $journey->refresh();
        $stop->refresh();

        $this->assertSame('Luxor at first light', $journey->getTranslation('title', 'en'));
        $this->assertSame('4100.00', $journey->base_adult_price);
        $this->assertFalse($journey->is_featured);
        $this->assertSame(ContentStatus::Draft, $journey->status);
        $this->assertSame('Hotel pick-up', $stop->getTranslation('title', 'en'));
        $this->assertSame('crown', $stop->icon);
    }

    public function test_a_rewritten_translation_is_never_replaced_by_the_imported_one(): void
    {
        $journey = $this->luxor();
        $journey->setTranslation('title', 'fr', 'Louxor, rive ouest');
        $journey->save();

        $this->seed(JourneySeeder::class);

        $this->assertSame('Louxor, rive ouest', $this->luxor()->getTranslation('title', 'fr'));
    }

    /**
     * Clearing an optional translation is an editorial decision, and it has
     * to survive the next `db:seed`.
     *
     * It very nearly does not: spatie/laravel-translatable removes a
     * locale's key entirely when its value is set to an empty string, so a
     * field someone emptied looks exactly like one that was never written.
     * An import that fills in "whatever is missing" would put the old copy
     * straight back. SeededTranslations is what makes the difference —
     * a language is offered once, and after that the field is the
     * administrator's.
     */
    public function test_a_translation_an_administrator_cleared_is_not_written_back(): void
    {
        $journey = $this->luxor();
        $journey->setTranslation('overview', 'de', '');
        $journey->save();

        // The underlying package has genuinely dropped the key, which is why
        // "is it missing?" is not a question the import can rely on.
        $this->assertFalse($journey->fresh()->hasTranslation('overview', 'de'));

        $this->seed(JourneySeeder::class);

        $this->assertFalse($this->luxor()->hasTranslation('overview', 'de'));
        // The languages around it are untouched.
        $this->assertNotEmpty($this->luxor()->getTranslation('overview', 'fr', false));
    }

    public function test_clearing_a_card_or_a_photo_caption_survives_the_next_import_too(): void
    {
        $journey = $this->luxor();

        $stop = $journey->itineraryStops()->first();
        $stop->setTranslation('description', 'ru', '');
        $stop->save();

        $photo = $journey->galleryImages()->first();
        $photo->setTranslation('alt', 'zh', '');
        $photo->save();

        $this->seed(JourneySeeder::class);

        $this->assertFalse($stop->fresh()->hasTranslation('description', 'ru'));
        $this->assertFalse($photo->fresh()->hasTranslation('alt', 'zh'));
    }

    public function test_a_home_page_card_cleared_by_an_administrator_is_not_written_back(): void
    {
        $card = PageSectionItem::query()
            ->whereHas('pageSection', fn ($query) => $query->where('section_key', 'why_travel'))
            ->orderBy('sort_order')
            ->firstOrFail();

        $card->setTranslation('description', 'fr', '');
        $card->save();

        $this->seed(JourneysPageSeeder::class);

        $this->assertFalse($card->fresh()->hasTranslation('description', 'fr'));
    }

    /**
     * The ledger must not freeze content at the languages that existed when
     * a row was first imported: a language added to the import later still
     * reaches rows that were created before it.
     */
    public function test_a_language_the_import_has_never_offered_is_still_written(): void
    {
        $journey = $this->luxor();

        // Simulate a row imported before Chinese was part of the catalogue:
        // the value is gone and so is the record of ever having written it.
        $journey->forgetTranslation('title', 'zh');
        $journey->save();
        DB::table('seeded_translations')
            ->where('subject_type', $journey->getMorphClass())
            ->where('subject_id', $journey->getKey())
            ->where('attribute', 'title')
            ->where('locale', 'zh')
            ->delete();

        $this->seed(JourneySeeder::class);

        $this->assertSame('卢克索西岸的黎明', $this->luxor()->getTranslation('title', 'zh'));
    }

    public function test_re_running_the_import_never_replaces_an_uploaded_photo(): void
    {
        $journey = $this->luxor();
        $journey->clearMediaCollection('cover');
        $journey->addMedia(UploadedFile::fake()->image('new-cover.jpg'))->toMediaCollection('cover');
        $uploadedId = $journey->getFirstMedia('cover')->id;

        $this->seed(JourneySeeder::class);

        $journey->refresh();

        $this->assertSame($uploadedId, $journey->getFirstMedia('cover')->id);
        $this->assertCount(1, $journey->getMedia('cover'));
        $this->assertSame('new-cover.jpg', $journey->getFirstMedia('cover')->file_name);
    }

    public function test_re_running_the_import_keeps_a_rearranged_recommendation_list(): void
    {
        $journey = $this->luxor();
        $journey->relatedLinks()->delete();
        JourneyRelatedLink::create([
            'journey_id' => $journey->id,
            'related_journey_id' => Journey::query()->where('slug', 'cairo-city-tour')->value('id'),
            'sort_order' => 1,
        ]);

        $this->seed(JourneySeeder::class);

        $this->assertSame(['cairo-city-tour'], $journey->fresh()->relatedJourneys->pluck('slug')->all());
    }

    public function test_a_content_card_deleted_by_an_administrator_is_not_recreated_in_a_different_slot(): void
    {
        $journey = $this->luxor();
        $journey->goodToKnowItems()->where('sort_order', 3)->delete();

        $this->seed(JourneySeeder::class);

        // The slot is empty, so the import fills it — with that card, in its
        // own position, leaving the others where they are.
        $this->assertCount(6, $journey->fresh()->goodToKnowItems);
        $this->assertSame(
            [1, 2, 3, 4, 5, 6],
            $journey->fresh()->goodToKnowItems->pluck('sort_order')->all(),
        );
        $this->assertSame(
            JourneyContentGroup::GoodToKnow,
            $journey->fresh()->goodToKnowItems->first()->group,
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function apiSections(string $pageKey, string $locale = 'en'): array
    {
        $sections = $this->getJson("/api/public/pages/{$pageKey}/sections?lang={$locale}")
            ->assertOk()
            ->json('data.sections');

        return collect($sections)->keyBy('section_key')->all();
    }
}
