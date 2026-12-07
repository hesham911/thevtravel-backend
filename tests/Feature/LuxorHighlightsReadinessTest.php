<?php

namespace Tests\Feature;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyPricingSetting;
use App\Services\Journeys\JourneyDepartureCosting;
use Database\Seeders\LuxorDayTripFromHurghadaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class LuxorHighlightsReadinessTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private const SLUG = 'luxor-day-trip-from-hurghada';

    private function seedTour(bool $published = true): Journey
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(LuxorDayTripFromHurghadaSeeder::class);
        $journey = Journey::where('slug', self::SLUG)->firstOrFail();
        $journey->update(array_intersect_key(Journey::factory()->withOperatingCosts()->raw(), array_flip(Journey::PRICING_COLUMNS)));
        $this->configureExchangeRate();
        if ($published) {
            $journey->update(['status' => ContentStatus::Published]);
        }

        return $journey;
    }

    private function party(int $adults = 2, array $children = [], string $type = 'private'): array
    {
        return [
            'travel_date' => now()->addWeeks(3)->toDateString(),
            'booking_type' => $type,
            'adults_count' => $adults,
            'children' => $children,
        ];
    }

    private function customer(Journey $journey): array
    {
        return [
            'journey_id' => $journey->id,
            'full_name' => 'Local verification traveler',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
        ];
    }

    private function quote(array $party): TestResponse
    {
        return $this->postJson('/api/public/journeys/'.self::SLUG.'/price-quote', $party);
    }

    public function test_standalone_seed_is_scoped_repeatable_and_preserves_administrator_ownership(): void
    {
        $other = Journey::factory()->create(['slug' => 'luxor-highlights']);
        $otherBefore = $other->fresh()->getRawOriginal();
        $rateBefore = JourneyPricingSetting::current()->getRawOriginal();
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(LuxorDayTripFromHurghadaSeeder::class);
        $tour = Journey::where('slug', self::SLUG)->firstOrFail();
        $this->assertSame(ContentStatus::Draft, $tour->status);
        $this->assertNull($tour->minibus_cost_egp);
        $this->assertCount(3, $tour->operating_cost_items);
        $this->assertSame('35.00', $tour->passenger_markups[2]);
        $this->assertSame('6000.00', $tour->private_vehicle_cost_egp);
        $counts = $this->seedCounts();
        $identity = $tour->id;
        $mediaIds = Media::pluck('id')->all();
        $tour->setTranslation('title', 'fr', 'Titre administrateur');
        $tour->setTranslation('overview', 'de', '');
        $this->repriceGuide($tour, '4500.00');
        $edited = $tour->fresh()->getRawOriginal();

        $this->seed(LuxorDayTripFromHurghadaSeeder::class);

        $this->assertSame($counts, $this->seedCounts());
        $this->assertSame($identity, $tour->fresh()->id);
        $this->assertSame($edited, $tour->fresh()->getRawOriginal());
        $this->assertSame($mediaIds, Media::pluck('id')->all());
        $this->assertSame($otherBefore, $other->fresh()->getRawOriginal());
        $this->assertSame($rateBefore, JourneyPricingSetting::current()->getRawOriginal());
        $this->assertDatabaseCount('journeys', 2);
    }

    private function seedCounts(): array
    {
        return collect(['journeys', 'journey_content_items', 'journey_gallery_images', 'seeded_translations', 'media', 'journey_bookings'])
            ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
    }

    public function test_approved_content_media_and_seo_are_complete_in_all_public_languages(): void
    {
        $tour = $this->seedTour();
        $approved = json_decode(file_get_contents(database_path('data/official-journeys.json')), true, flags: JSON_THROW_ON_ERROR)[0];
        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $this->assertSame($approved['overview'][$locale], $tour->getTranslation('overview', $locale, false));
            $this->assertSame(array_column(array_column($approved['itinerary_stops'], 'title'), $locale), $tour->itineraryStops->map(fn ($stop): string => $stop->getTranslation('title', $locale, false))->all());
        }
        $this->assertCount(4, $tour->galleryImages);
        $this->assertSame('official-karnak-cover-1600.webp', $tour->getFirstMedia('cover')->file_name);
        $this->assertSame([
            'official-karnak-gallery-1600.webp', 'official-valley-kings-gallery-1600.webp',
            'official-hatshepsut-gallery-1600.webp', 'official-colossi-gallery-1600.webp',
        ], $tour->galleryImages->map(fn ($image): string => $image->getFirstMedia('image')->file_name)->all());
        foreach (Media::all() as $media) {
            $this->assertFileExists($media->getPath());
            $dimensions = getimagesize($media->getPath());
            $this->assertSame([1600, $media->collection_name === 'cover' ? 1000 : 640], [$dimensions[0], $dimensions[1]]);
            $this->assertSame('image/webp', $media->mime_type);
            foreach ($media->responsiveImages()->files as $file) {
                $this->assertTrue(Storage::disk($media->disk)->exists(PathGeneratorFactory::create($media)->getPathForResponsiveImages($media).$file->fileName));
            }
        }
        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            foreach (['title', 'short_description', 'overview', 'meta_title', 'meta_description', 'image_alt'] as $attribute) {
                $this->assertNotEmpty($tour->getTranslation($attribute, $locale, false));
            }
            $data = $this->getJson('/api/public/journeys/'.self::SLUG.'?lang='.$locale)->assertOk()
                ->assertJsonPath('data.seo.is_indexable', true)->assertJsonCount(6, 'data.seo.alternates')->json('data');
            $this->assertStringEndsWith('/'.$locale.'/journeys/'.self::SLUG, $data['seo']['canonical_url']);
            $this->assertStringContainsString('640w', $data['image']['srcset']);
            $this->assertStringContainsString('960w', $data['image']['srcset']);
            $this->assertStringContainsString('1600w', $data['image']['srcset']);
            foreach ($data['gallery']['photos'] as $photo) {
                $this->assertNotEmpty($photo['alt']);
                $this->assertNotEmpty($photo['caption']);
                $this->assertNotEmpty($photo['thumbnail_url']);
            }
        }
        $this->get('/sitemap.xml')->assertOk()->assertSee('/en/journeys/'.self::SLUG, false);
    }

    public static function approvedParties(): array
    {
        return [
            'one adult' => [1, [], 'private', '324.00', '324.00'],
            'two adults' => [2, [], 'private', '203.00', '406.00'],
            'three adults' => [3, [], 'private', '162.00', '486.00'],
            'four adults' => [4, [], 'group', '150.00', '600.00'],
            'five adults' => [5, [], 'group', '135.00', '675.00'],
            'six adults' => [6, [], 'group', '125.00', '750.00'],
            'seven adults' => [7, [], 'group', '118.00', '826.00'],
            'eight adults' => [8, [], 'group', '113.00', '904.00'],
            'age five' => [1, [['age' => 5]], 'private', '203.00', '304.50'],
            'age twelve' => [1, [['age' => 12]], 'private', '203.00', '304.50'],
            'infant' => [1, [['age' => 2]], 'private', '203.00', '203.00'],
            'two adults child infant' => [2, [['age' => 7], ['age' => 2]], 'group', '150.00', '375.00'],
            'multiple children' => [1, [['age' => 5], ['age' => 12]], 'private', '162.00', '324.00'],
            'multiple infants' => [1, [['age' => 0], ['age' => 4]], 'private', '162.00', '162.00'],
        ];
    }

    #[DataProvider('approvedParties')]
    public function test_actual_quote_and_booking_snapshot_match_approved_prices(int $adults, array $children, string $type, string $adultPrice, string $total): void
    {
        $tour = $this->seedTour();
        $party = $this->party($adults, $children, $type);
        $quote = $this->quote($party)->assertOk()->assertJsonPath('data.adult_price', $adultPrice)->assertJsonPath('data.total', $total);
        $this->postJson('/api/public/journey-bookings', [
            ...$party, ...$this->customer($tour), 'quote_token' => $quote->json('data.quote_token'),
            'original_price_amount' => '0.01', 'final_price_amount' => '0.01',
        ])->assertCreated();
        $booking = JourneyBooking::sole();
        $this->assertSame(JourneyBookingStatus::Pending, $booking->status);
        $this->assertSame($total, $booking->original_price_amount);
        $this->assertSame($adultPrice, $booking->original_base_adult_price);
        $this->assertSame('50.0000', $booking->egp_per_usd_used);
        $this->assertNull($booking->final_price_amount);
        $before = $booking->getRawOriginal();

        $this->seed(LuxorDayTripFromHurghadaSeeder::class);

        $this->assertSame($before, $booking->fresh()->getRawOriginal());
    }

    /**
     * The 9–16 loop previously expected every one of those sizes to be
     * refused. Nine to twelve are, because no minibus has been priced; from
     * thirteen the journey is deliberately quoted on request instead, which
     * is the approved behaviour for a party the automatic model does not
     * cover. Asserting a refusal there described the system before price on
     * request existed, so it is stated as the two different outcomes it
     * actually has — and the refusal below still has to hold, because an
     * unpriced minibus must never be costed from the microbus.
     */
    public function test_missing_rate_minibus_and_invalid_parties_are_refused_without_bookings(): void
    {
        $tour = $this->seedTour();
        foreach (range(9, 12) as $size) {
            $this->quote($this->party($size, [], 'group'))->assertUnprocessable();
            $this->travel(1)->minutes();
        }
        foreach (range(13, 16) as $size) {
            $this->quote($this->party($size, [], 'group'))->assertOk()
                ->assertJsonPath('data.price_on_request', true)
                ->assertJsonPath('data.total', null)
                ->assertJsonPath('data.adult_price', null);
            $this->travel(1)->minutes();
        }
        // A party that does not suit the type it asked for is refused
        // outright, and so is one with no adult in it. A party of 17 is NOT
        // in this list: it exceeds the largest vehicle the operation runs,
        // which is exactly what price on request is for, and it is asserted
        // as such below. (This loop never ran before: the 9–16 assertion
        // above aborted the test first.)
        foreach ([$this->party(0, [['age' => 7]]), $this->party(4), $this->party(3, [], 'group')] as $party) {
            $this->quote($party)->assertUnprocessable();
            $this->postJson('/api/public/journey-bookings', [...$party, ...$this->customer($tour)])->assertUnprocessable();
        }
        $this->quote($this->party(17, [], 'group'))->assertOk()->assertJsonPath('data.price_on_request', true);
        $this->configureExchangeRate(null);
        $this->quote($this->party())->assertUnprocessable();
        $this->assertDatabaseCount('journey_bookings', 0);
    }

    /**
     * The price change this test makes is now a change to the configured
     * guide expense rather than to a `guide_cost_egp` column.
     *
     * It used to write that column, which by then was read only when a
     * journey had NO configured expenses — so on this tour it changed
     * nothing, the old quote stayed valid and the test asserted a conflict
     * that could not happen. The assertion was right and the fixture was
     * stale: the column is gone, the expense row is the cost, and changing
     * it invalidates the quote exactly as the test always said it should.
     */
    public function test_price_change_rejects_old_quote_then_accepts_fresh_quote_and_keeps_history(): void
    {
        $tour = $this->seedTour();
        $party = $this->party();
        $old = $this->quote($party)->assertOk()->assertJsonPath('data.total', '406.00');

        $this->repriceGuide($tour, '9000.00');

        $this->postJson('/api/public/journey-bookings', [...$party, ...$this->customer($tour), 'quote_token' => $old->json('data.quote_token')])->assertConflict();
        $this->assertDatabaseCount('journey_bookings', 0);
        // 6 000 car + 9 000 guide + 2 x 3 000 per traveller = 21 000 EGP,
        // 420 USD at 50, 567 with the 35% markup, 284 per adult once the
        // unit rounds up to whole dollars.
        $fresh = $this->quote($party)->assertOk()->assertJsonPath('data.total', '568.00');
        $this->postJson('/api/public/journey-bookings', [...$party, ...$this->customer($tour), 'quote_token' => $fresh->json('data.quote_token')])->assertCreated();
        $booking = JourneyBooking::sole();
        $before = $booking->getRawOriginal();
        $this->configureExchangeRate('40.0000');
        $this->repriceGuide($tour, '3000.00');
        $this->seed(LuxorDayTripFromHurghadaSeeder::class);
        $this->assertSame($before, $booking->fresh()->getRawOriginal());
    }

    /** Moves the configured guide expense, by its stable key. */
    private function repriceGuide(Journey $tour, string $costEgp): void
    {
        $tour->forceFill(['operating_cost_items' => array_map(
            fn (array $item): array => $item['basis'] === 'per_departure' ? [...$item, 'cost_egp' => $costEgp] : $item,
            $tour->fresh()->operating_cost_items,
        )])->save();
    }

    public function test_tampered_and_expired_quote_tokens_cannot_create_a_booking(): void
    {
        $tour = $this->seedTour();
        $party = $this->party();
        $quote = $this->quote($party)->assertOk();
        $this->postJson('/api/public/journey-bookings', [
            ...$party, ...$this->customer($tour), 'quote_token' => 'tampered-token',
        ])->assertConflict();
        $this->travel(31)->minutes();
        $this->postJson('/api/public/journey-bookings', [
            ...$party, ...$this->customer($tour), 'quote_token' => $quote->json('data.quote_token'),
        ])->assertConflict();
        $this->assertDatabaseCount('journey_bookings', 0);
    }

    public function test_filament_renders_the_approved_tour_costs_media_and_price_preview(): void
    {
        $tour = $this->seedTour(false);
        $this->seedPermissions();
        $admin = $this->adminWith('content.view', 'content.update', 'content.publish', 'journey_pricing.view', 'journey_pricing.update');

        Livewire::actingAs($admin, 'admin')
            ->test(EditJourney::class, ['record' => $tour->id])
            ->assertSuccessful()
            ->assertSee('324.00')
            ->assertSee('113.00')
            ->assertFormSet([
                'private_vehicle_cost_egp' => '6000.00',
                'microbus_cost_egp' => '9000.00',
            ]);
    }

    public function test_two_real_tour_groups_merge_without_repricing_and_exclude_cancellations(): void
    {
        $tour = $this->seedTour();
        $this->seedPermissions();
        $admin = $this->journeyAdmin();
        $departure = app(CreateJourneyDeparture::class)->handle($admin, $tour, now()->addWeeks(3)->toDateString());
        $bookings = [];
        foreach (range(1, 2) as $index) {
            $booking = app(CreateJourneyBooking::class)->handle([...$this->party(4, [], 'group'), ...$this->customer($tour)], $admin);
            $bookings[] = $booking;
            $departure = app(AssignBookingToDeparture::class)->handle($admin, $departure, $booking);
        }
        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame(8, $economics->passengerCount);
        $this->assertSame('microbus', $economics->vehicle->value);
        $this->assertSame('1200.00', $economics->revenueUsd);
        $this->assertSame('36000.00', $economics->estimatedCostEgp);
        $this->assertSame('480.00', $economics->estimatedProfitUsd());
        $bookings[1]->forceFill(['status' => JourneyBookingStatus::Cancelled])->save();
        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame(4, $economics->passengerCount);
        $this->assertSame('600.00', $economics->revenueUsd);
        $this->assertSame('24000.00', $economics->estimatedCostEgp);
        foreach ($bookings as $booking) {
            $this->assertSame('600.00', $booking->fresh()->original_price_amount);
        }
    }
}
