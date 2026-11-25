<?php

namespace Tests\Feature\Journeys;

use App\Enums\ContentStatus;
use App\Enums\JourneyContentGroup;
use App\Models\Destination;
use App\Models\Interest;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use App\Models\JourneyGalleryImage;
use App\Models\JourneyPricingSetting;
use App\Models\JourneyRelatedLink;
use App\Services\Journeys\JourneyCostPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The public journey endpoints: the catalogue the /journeys page reads, one
 * journey by slug, and the filter vocabulary both the catalogue controls
 * and the home page's destination cards are built from.
 *
 * The things that must hold whatever else changes: nothing unpublished
 * leaves the API, filters and sorting happen in the database with a total
 * order, and a journey carries no invented rating.
 */
class JourneyPublicApiTest extends TestCase
{
    use RefreshDatabase;

    private Destination $luxor;

    private Destination $aswan;

    private Interest $culture;

    private Interest $nile;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->luxor = Destination::factory()->create(['slug' => 'luxor', 'name' => ['en' => 'Luxor', 'fr' => 'Louxor']]);
        $this->aswan = Destination::factory()->create(['slug' => 'aswan', 'name' => ['en' => 'Aswan']]);
        $this->culture = Interest::factory()->create(['slug' => 'culture-history', 'name' => ['en' => 'Culture & History'], 'icon' => 'landmark']);
        $this->nile = Interest::factory()->create(['slug' => 'nile-cruising', 'name' => ['en' => 'Nile & Cruising'], 'icon' => 'sailboat']);
    }

    private function journey(array $attributes = []): Journey
    {
        return Journey::factory()->create(array_merge([
            'destination_id' => $this->luxor->id,
            'interest_id' => $this->culture->id,
        ], $attributes));
    }

    /**
     * A journey configured for the cost model, optionally with its microbus
     * priced differently — which is how these tests vary the price without
     * touching anything a customer sees.
     */
    private function costedJourney(string $slug, string $microbusCost = '9000.00'): Journey
    {
        return Journey::factory()->withOperatingCosts()->create([
            'slug' => $slug,
            'destination_id' => $this->luxor->id,
            'interest_id' => $this->culture->id,
            'microbus_cost_egp' => $microbusCost,
        ]);
    }

    private function configureExchangeRate(string $egpPerUsd = '50.0000'): void
    {
        JourneyPricingSetting::current()->forceFill(['egp_per_usd' => $egpPerUsd])->save();
    }

    // ── Listing ────────────────────────────────────────────────────────────

    public function test_the_catalogue_lists_only_published_journeys(): void
    {
        $this->journey(['slug' => 'published-one']);
        $this->journey(['slug' => 'archived-one', 'status' => ContentStatus::Archived]);
        Journey::factory()->draft()->create(['slug' => 'draft-one', 'destination_id' => $this->luxor->id]);

        $response = $this->getJson('/api/public/journeys')->assertOk();

        $this->assertSame(['published-one'], array_column($response->json('data'), 'slug'));
        $this->assertSame(1, $response->json('meta.total'));
    }

    public function test_destination_and_interest_filters_match_on_the_slug(): void
    {
        $this->journey(['slug' => 'luxor-culture']);
        $this->journey(['slug' => 'aswan-culture', 'destination_id' => $this->aswan->id]);
        $this->journey(['slug' => 'luxor-nile', 'interest_id' => $this->nile->id]);

        $this->assertSame(
            ['luxor-culture', 'luxor-nile'],
            array_column($this->getJson('/api/public/journeys?destination=luxor')->assertOk()->json('data'), 'slug'),
        );

        $this->assertSame(
            ['luxor-culture', 'aswan-culture'],
            array_column($this->getJson('/api/public/journeys?interest=culture-history')->assertOk()->json('data'), 'slug'),
        );

        $this->assertSame(
            ['luxor-culture'],
            array_column($this->getJson('/api/public/journeys?destination=luxor&interest=culture-history')->assertOk()->json('data'), 'slug'),
        );
    }

    public function test_an_unknown_filter_returns_an_empty_page_rather_than_everything(): void
    {
        $this->journey(['slug' => 'one']);

        $response = $this->getJson('/api/public/journeys?destination=atlantis')->assertOk();

        $this->assertSame([], $response->json('data'));
        $this->assertSame(0, $response->json('meta.total'));
    }

    /**
     * Price ordering follows the cost model, not the old catalogue column.
     *
     * The three priced journeys differ only in what their microbus costs, so
     * the order is produced by the operating costs rather than by anything
     * somebody typed; the fourth has no costs configured and cannot be
     * booked at any price, so it sorts last in both directions.
     */
    public function test_the_sort_modes_order_by_price_and_a_journey_without_one_sorts_last(): void
    {
        $this->configureExchangeRate();

        $this->costedJourney('mid', '9000.00');
        $this->costedJourney('cheap', '3000.00');
        $this->costedJourney('dear', '21000.00');
        // No operating costs at all, and a high catalogue price that must
        // not pull it to the top: the old column is not read any more.
        $this->journey(['slug' => 'on-request', 'base_adult_price' => '9999.00']);

        $this->assertSame(
            ['cheap', 'mid', 'dear', 'on-request'],
            array_column($this->getJson('/api/public/journeys?sort=price-asc')->assertOk()->json('data'), 'slug'),
        );

        $this->assertSame(
            ['dear', 'mid', 'cheap', 'on-request'],
            array_column($this->getJson('/api/public/journeys?sort=price-desc')->assertOk()->json('data'), 'slug'),
        );
    }

    public function test_sort_uses_the_cheapest_bookable_tier_and_rounded_usd_ties(): void
    {
        $this->configureExchangeRate();
        $first = $this->costedJourney('private-is-cheaper');
        $first->update(['private_vehicle_cost_egp' => '0', 'private_markup_percentage' => '0', 'minibus_cost_egp' => '900000']);
        $second = $this->costedJourney('ordinary');
        $pricing = app(JourneyCostPricing::class);
        $this->assertLessThan((float) $pricing->lowestAdultPrice($second), (float) $pricing->lowestAdultPrice($first));
        $this->assertSame([$first->slug, $second->slug], array_column($this->getJson('/api/public/journeys?sort=price-asc')->assertOk()->json('data'), 'slug'));

        $first->update(['private_vehicle_cost_egp' => '6000', 'private_markup_percentage' => '35', 'minibus_cost_egp' => null, 'microbus_cost_egp' => '9001']);
        $this->assertSame($pricing->lowestAdultPrice($first->fresh()), $pricing->lowestAdultPrice($second));
        $this->assertSame([$first->slug, $second->slug], array_column($this->getJson('/api/public/journeys?sort=price-desc')->assertOk()->json('data'), 'slug'));
    }

    public function test_an_unknown_sort_is_rejected_rather_than_reaching_the_query(): void
    {
        $this->journey();

        $this->getJson('/api/public/journeys?sort=price); drop table journeys;--')
            ->assertStatus(422)
            ->assertJsonValidationErrors('sort');
    }

    /**
     * Journeys tied on their position must still have a total order, or a
     * page boundary would drop or repeat one as the pages are walked.
     */
    public function test_pagination_never_drops_or_repeats_a_journey_when_positions_tie(): void
    {
        foreach (range(1, 7) as $index) {
            $this->journey(['slug' => "tied-{$index}", 'sort_order' => 0]);
        }

        $first = array_column($this->getJson('/api/public/journeys?per_page=3&page=1')->assertOk()->json('data'), 'slug');
        $second = array_column($this->getJson('/api/public/journeys?per_page=3&page=2')->assertOk()->json('data'), 'slug');
        $third = array_column($this->getJson('/api/public/journeys?per_page=3&page=3')->assertOk()->json('data'), 'slug');

        $seen = [...$first, ...$second, ...$third];

        $this->assertCount(7, $seen);
        $this->assertSame($seen, array_unique($seen));
    }

    public function test_the_catalogue_resolves_every_translatable_value_to_the_requested_language(): void
    {
        $this->journey([
            'slug' => 'bilingual',
            'title' => ['en' => 'Luxor at dawn', 'fr' => 'Louxor à l’aube'],
            'short_description' => ['en' => 'Morning light.', 'fr' => 'Lumière du matin.'],
        ]);

        $card = $this->getJson('/api/public/journeys?lang=fr')->assertOk()->json('data.0');

        $this->assertSame('Louxor à l’aube', $card['title']);
        $this->assertSame('Lumière du matin.', $card['short_description']);
        $this->assertSame('Louxor', $card['destination']['name']);
    }

    public function test_a_language_with_no_translation_falls_back_to_english(): void
    {
        $this->journey(['slug' => 'english-only', 'title' => ['en' => 'Luxor at dawn']]);

        $card = $this->getJson('/api/public/journeys?lang=zh')->assertOk()->json('data.0');

        $this->assertSame('Luxor at dawn', $card['title']);
    }

    /**
     * Ukrainian is served exactly as the other content languages are:
     * ?lang=uk resolves the Ukrainian value where one is written, and the
     * English one where it is not, so a half-translated catalogue reads in
     * English rather than going blank.
     */
    public function test_ukrainian_is_served_and_falls_back_to_english_field_by_field(): void
    {
        $this->journey([
            'slug' => 'ukrainian',
            'title' => ['en' => 'Luxor at dawn', 'uk' => 'Луксор на зорі'],
            'short_description' => ['en' => 'Morning light.'],
        ]);

        $card = $this->getJson('/api/public/journeys?lang=uk')->assertOk()->json('data.0');

        $this->assertSame('Луксор на зорі', $card['title']);
        $this->assertSame('Morning light.', $card['short_description']);
    }

    public function test_an_unsupported_language_still_answers_in_english(): void
    {
        $this->journey(['slug' => 'english-only', 'title' => ['en' => 'Luxor at dawn']]);

        $card = $this->getJson('/api/public/journeys?lang=xx')->assertOk()->json('data.0');

        $this->assertSame('Luxor at dawn', $card['title']);
    }

    public function test_a_card_reports_no_reviews_rather_than_an_invented_rating(): void
    {
        $this->journey();

        $card = $this->getJson('/api/public/journeys')->assertOk()->json('data.0');

        $this->assertNull($card['reviews']['average_rating']);
        $this->assertSame(0, $card['reviews']['count']);
    }

    public function test_the_featured_row_is_the_admins_own_order(): void
    {
        $this->journey(['slug' => 'third', 'is_featured' => true, 'featured_sort_order' => 3]);
        $this->journey(['slug' => 'first', 'is_featured' => true, 'featured_sort_order' => 1]);
        $this->journey(['slug' => 'second', 'is_featured' => true, 'featured_sort_order' => 2]);
        $this->journey(['slug' => 'not-featured']);
        Journey::factory()->draft()->create(['slug' => 'featured-draft', 'is_featured' => true, 'featured_sort_order' => 0]);

        $featured = $this->getJson('/api/public/journeys?featured=1')->assertOk()->json('data.journeys');

        $this->assertSame(['first', 'second', 'third'], array_column($featured, 'slug'));
    }

    /**
     * The one failure mode that would quietly undo the whole feature: a
     * catalogue with nothing featured in it answering with the catalogue.
     * The home page would then show journeys no one chose to promote, and
     * the admin's Featured switch would look broken rather than empty.
     */
    public function test_a_catalogue_with_nothing_featured_returns_nothing_rather_than_everything(): void
    {
        $this->journey(['slug' => 'ordinary-one']);
        $this->journey(['slug' => 'ordinary-two']);
        Journey::factory()->draft()->create(['slug' => 'draft-and-featured', 'is_featured' => true]);

        $featured = $this->getJson('/api/public/journeys?featured=1')->assertOk()->json('data.journeys');

        $this->assertSame([], $featured);

        // The catalogue itself is untouched by that emptiness.
        $catalogue = $this->getJson('/api/public/journeys')->assertOk()->json('data');
        $this->assertNotEmpty($catalogue);
    }

    public function test_the_featured_row_honours_the_home_pages_card_limit(): void
    {
        foreach (range(1, 5) as $position) {
            $this->journey([
                'slug' => "featured-{$position}",
                'is_featured' => true,
                'featured_sort_order' => $position,
            ]);
        }

        $featured = $this->getJson('/api/public/journeys?featured=1&per_page=3')->assertOk()->json('data.journeys');

        $this->assertSame(['featured-1', 'featured-2', 'featured-3'], array_column($featured, 'slug'));
    }

    /**
     * Unfeaturing in the dashboard is a plain column write and the featured
     * row is read straight from the table, so the next request already
     * reflects it — there is no cached copy to go stale.
     */
    public function test_unfeaturing_a_journey_removes_it_from_the_next_response(): void
    {
        $journey = $this->journey(['slug' => 'promoted', 'is_featured' => true, 'featured_sort_order' => 1]);

        $this->assertSame(
            ['promoted'],
            array_column($this->getJson('/api/public/journeys?featured=1')->assertOk()->json('data.journeys'), 'slug'),
        );

        $journey->update(['is_featured' => false]);

        $this->assertSame([], $this->getJson('/api/public/journeys?featured=1')->assertOk()->json('data.journeys'));
    }

    // ── Filters ────────────────────────────────────────────────────────────

    public function test_the_filter_vocabulary_counts_only_published_journeys_and_hides_empty_options(): void
    {
        $this->journey(['slug' => 'a']);
        $this->journey(['slug' => 'b']);
        Journey::factory()->draft()->create(['slug' => 'c', 'destination_id' => $this->luxor->id, 'interest_id' => $this->culture->id]);
        // Aswan and "Nile & Cruising" have nothing published behind them.

        $data = $this->getJson('/api/public/journeys/filters')->assertOk()->json('data');

        $this->assertSame([['luxor', 2]], array_map(
            fn (array $d): array => [$d['slug'], $d['journeys_count']],
            $data['destinations'],
        ));
        $this->assertSame([['culture-history', 2]], array_map(
            fn (array $i): array => [$i['slug'], $i['journeys_count']],
            $data['interests'],
        ));
    }

    public function test_the_home_destination_cards_carry_their_photo_and_a_filtered_catalogue_link(): void
    {
        $this->luxor->update(['is_featured_on_home' => true, 'home_sort_order' => 1, 'image_alt' => ['en' => 'Karnak columns']]);
        $this->luxor->addMedia(UploadedFile::fake()->image('karnak.jpg'))->toMediaCollection('image');
        $this->journey();

        $cards = $this->getJson('/api/public/journeys/filters')->assertOk()->json('data.home_destinations');

        $this->assertCount(1, $cards);
        $this->assertSame('/journeys?destination=luxor', $cards[0]['journeys_path']);
        $this->assertSame('Karnak columns', $cards[0]['image']['alt']);
        $this->assertNotNull($cards[0]['image']['url']);
        $this->assertStringStartsWith('http', $cards[0]['image']['url']);
    }

    public function test_the_filters_endpoint_is_not_read_as_a_journey_slug(): void
    {
        $this->journey(['slug' => 'filters']);

        $this->getJson('/api/public/journeys/filters')
            ->assertOk()
            ->assertJsonStructure(['data' => ['destinations', 'interests', 'home_destinations', 'age_bands']]);
    }

    // ── Detail ─────────────────────────────────────────────────────────────

    public function test_journey_content_without_uploaded_artwork_has_a_supported_library_icon(): void
    {
        $journey = $this->journey(['slug' => 'journey-with-library-icons']);
        JourneyContentItem::factory()->group(JourneyContentGroup::GoodToKnow)->create([
            'journey_id' => $journey->id, 'icon' => null,
        ]);
        JourneyContentItem::factory()->group(JourneyContentGroup::Included)->create([
            'journey_id' => $journey->id, 'icon' => 'unknown-icon',
        ]);
        JourneyContentItem::factory()->group(JourneyContentGroup::Feature)->create([
            'journey_id' => $journey->id, 'icon' => 'landmark',
        ]);

        $this->getJson('/api/public/journeys/journey-with-library-icons')->assertOk()
            ->assertJsonPath('data.good_to_know.items.0.icon', 'help-circle')
            ->assertJsonPath('data.included.items.0.icon', 'check')
            ->assertJsonPath('data.overview.features.0.icon', 'landmark');
    }

    public function test_a_journey_is_served_by_slug_with_every_section_it_owns(): void
    {
        $journey = $this->journey(['slug' => 'luxor-west-bank-at-dawn', 'overview' => ['en' => 'Begin at sunrise.']]);

        JourneyContentItem::factory()->group(JourneyContentGroup::Feature)->create(['journey_id' => $journey->id, 'title' => ['en' => 'Iconic sites'], 'sort_order' => 1]);
        JourneyContentItem::factory()->group(JourneyContentGroup::ItineraryStop)->create(['journey_id' => $journey->id, 'title' => ['en' => 'Morning pick-up'], 'time_label' => '07:00', 'sort_order' => 1]);
        JourneyContentItem::factory()->group(JourneyContentGroup::Included)->create(['journey_id' => $journey->id, 'title' => ['en' => 'Private vehicle'], 'sort_order' => 1]);
        JourneyContentItem::factory()->group(JourneyContentGroup::GoodToKnow)->create(['journey_id' => $journey->id, 'title' => ['en' => 'Pickup area'], 'sort_order' => 1]);

        $photo = JourneyGalleryImage::factory()->create(['journey_id' => $journey->id, 'alt' => ['en' => 'Colossi'], 'sort_order' => 1]);
        $photo->addMedia(UploadedFile::fake()->image('colossi.jpg'))->toMediaCollection('image');

        $data = $this->getJson('/api/public/journeys/luxor-west-bank-at-dawn')->assertOk()->json('data');

        $this->assertTrue($data['has_detail_content']);
        $this->assertSame('Begin at sunrise.', $data['overview']['body']);
        $this->assertSame('Iconic sites', $data['overview']['features'][0]['title']);
        $this->assertSame('07:00', $data['itinerary']['stops'][0]['time']);
        $this->assertSame('Private vehicle', $data['included']['items'][0]['title']);
        $this->assertSame('Pickup area', $data['good_to_know']['items'][0]['title']);
        $this->assertSame('Colossi', $data['gallery']['photos'][0]['alt']);
    }

    /**
     * The frontend's fixtures flagged such a record `catalogOnly`. It is a
     * statement about how complete the content is, not a third publication
     * state — the journey is published, it simply has no detail sections
     * written yet.
     */
    public function test_a_journey_with_no_detail_content_is_served_and_says_so(): void
    {
        $this->journey(['slug' => 'catalogue-only']);

        $data = $this->getJson('/api/public/journeys/catalogue-only')->assertOk()->json('data');

        $this->assertFalse($data['has_detail_content']);
        $this->assertSame([], $data['overview']['features']);
        $this->assertSame([], $data['itinerary']['stops']);
        $this->assertSame([], $data['gallery']['photos']);
        $this->assertNull($data['itinerary']['media']);
    }

    public function test_a_draft_journeys_url_answers_exactly_as_an_unknown_one(): void
    {
        Journey::factory()->draft()->create(['slug' => 'secret-journey']);

        $draft = $this->getJson('/api/public/journeys/secret-journey')->assertNotFound();
        $unknown = $this->getJson('/api/public/journeys/no-such-journey')->assertNotFound();

        $this->assertSame($unknown->json(), $draft->json());
    }

    public function test_an_archived_or_deleted_journey_is_not_reachable_by_slug(): void
    {
        $this->journey(['slug' => 'archived', 'status' => ContentStatus::Archived]);
        $this->journey(['slug' => 'deleted'])->delete();

        $this->getJson('/api/public/journeys/archived')->assertNotFound();
        $this->getJson('/api/public/journeys/deleted')->assertNotFound();
    }

    public function test_related_journeys_keep_the_admins_order_and_exclude_unpublished_ones(): void
    {
        $journey = $this->journey(['slug' => 'main']);
        $second = $this->journey(['slug' => 'second']);
        $first = $this->journey(['slug' => 'first']);
        $draft = Journey::factory()->draft()->create(['slug' => 'draft-related']);

        JourneyRelatedLink::create(['journey_id' => $journey->id, 'related_journey_id' => $second->id, 'sort_order' => 2]);
        JourneyRelatedLink::create(['journey_id' => $journey->id, 'related_journey_id' => $first->id, 'sort_order' => 1]);
        JourneyRelatedLink::create(['journey_id' => $journey->id, 'related_journey_id' => $draft->id, 'sort_order' => 3]);

        $related = $this->getJson('/api/public/journeys/main')->assertOk()->json('data.related');

        $this->assertSame(['first', 'second'], array_column($related, 'slug'));
    }

    public function test_the_detail_payload_carries_the_whole_age_band_policy_priced_for_the_journey(): void
    {
        $this->configureExchangeRate();
        $this->costedJourney('priced');

        $pricing = $this->getJson('/api/public/journeys/priced')->assertOk()->json('data.pricing');

        $this->assertSame('USD', $pricing['currency']);
        // The lowest price the journey can actually be booked at — eight
        // travellers sharing a microbus — not the 3 200 in the old column.
        $this->assertSame('112.50', $pricing['base_adult_price']);
        $this->assertSame('112.50', $pricing['adult_price_from']);
        $this->assertTrue($pricing['bookable']);
        $this->assertSame(
            [['infant', '0.00'], ['child', '56.25'], ['adult', '112.50']],
            array_map(fn (array $b): array => [$b['band'], $b['price']], $pricing['age_bands']),
        );

        // The party rules travel with the payload so the booking form
        // validates the bounds the backend enforces.
        $this->assertSame(
            [['private', 1, 3, false], ['group', 4, 255, true]],
            array_map(
                fn (array $type): array => [
                    $type['value'],
                    $type['min_travelers'],
                    $type['max_travelers'],
                    $type['shares_vehicle'],
                ],
                $pricing['booking_types'],
            ),
        );
    }

    /**
     * A journey with no operating costs is served as unbookable rather than
     * advertising its obsolete catalogue price.
     */
    public function test_a_journey_without_operating_costs_is_not_offered_a_price(): void
    {
        $this->configureExchangeRate();
        $this->journey(['slug' => 'unconfigured', 'base_adult_price' => '3200.00']);

        $this->getJson('/api/public/journeys/unconfigured')
            ->assertOk()
            ->assertJsonPath('data.pricing.base_adult_price', null)
            ->assertJsonPath('data.pricing.bookable', false);

        $card = $this->getJson('/api/public/journeys')->assertOk()->json('data.0');

        $this->assertNull($card['price']['amount']);
        $this->assertFalse($card['price']['bookable']);
    }

    public function test_a_journey_with_no_price_prices_no_band(): void
    {
        Journey::factory()->withoutPrice()->create(['slug' => 'on-request']);

        $pricing = $this->getJson('/api/public/journeys/on-request')->assertOk()->json('data.pricing');

        $this->assertNull($pricing['base_adult_price']);
        $this->assertNull($pricing['age_bands'][2]['price']);
    }

    public function test_guide_languages_are_named_in_the_requested_language_and_are_not_the_sites_own(): void
    {
        $this->journey(['slug' => 'guided', 'guide_languages' => ['en', 'es', 'xx']]);

        $languages = $this->getJson('/api/public/journeys/guided?lang=fr')->assertOk()->json('data.guide_languages');

        // "xx" is not a language this operator guides in, so it is dropped
        // rather than displayed; Spanish is offered although the site is not
        // served in it.
        $this->assertSame(['en', 'es'], array_column($languages, 'code'));
        $this->assertSame('Anglais', $languages[0]['name']);
    }
}
