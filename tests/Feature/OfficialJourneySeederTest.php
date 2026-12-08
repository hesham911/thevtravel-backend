<?php

namespace Tests\Feature;

use App\Enums\ContentStatus;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use App\Models\JourneyGalleryImage;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\OfficialJourneySeeder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class OfficialJourneySeederTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, int, int}> */
    public static function additionalOfficialJourneys(): array
    {
        return [
            'Cairo' => ['cairo-day-trip-from-hurghada', 5, 4],
            'Luxor balloon' => ['luxor-balloon-tour-from-hurghada', 7, 5],
        ];
    }

    #[DataProvider('additionalOfficialJourneys')]
    public function test_scoped_import_preserves_drafts_and_admin_edits_with_approved_initial_configuration(string $slug, int $stops, int $photos): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $seeder = app(OfficialJourneySeeder::class);
        $seeder->runForSlug($slug);
        $journey = Journey::where('slug', $slug)->firstOrFail();
        $this->assertDatabaseCount('journeys', 1);
        $this->assertSame(ContentStatus::Draft, $journey->status);
        $this->assertNull($journey->published_at);
        if ($slug === 'cairo-day-trip-from-hurghada') {
            foreach (Journey::PRICING_COLUMNS as $column) {
                if ($column === 'option_required') {
                    $this->assertFalse($journey->{$column});
                } else {
                    $this->assertNull($journey->{$column});
                }
            }
        } else {
            $this->assertSame('guide_cost_egp', $journey->guide_service_item_key);
            $this->assertSame('500.00', collect($journey->operating_cost_items)->firstWhere('key', 'balloon_activity')['cost_egp']);
        }
        $this->assertCount($stops, $journey->itineraryStops);
        $this->assertCount($photos, $journey->galleryImages);
        $mediaIds = Media::orderBy('id')->pluck('id')->all();
        $itemIds = JourneyContentItem::orderBy('id')->pluck('id')->all();
        $galleryIds = JourneyGalleryImage::orderBy('id')->pluck('id')->all();
        $journey->setTranslation('title', 'fr', 'Titre validé par le propriétaire');
        // An owner edit to a configured expense: the reseed must leave it.
        $journey->operating_cost_items = [
            ...($journey->operating_cost_items ?? []),
            ['key' => 'item_owner_edit', 'label' => ['en' => 'Owner expense'], 'cost_egp' => '4321.00', 'basis' => 'per_departure', 'applicability' => 'both', 'enabled' => true],
        ];
        $journey->save();
        $stop = $journey->itineraryStops->first();
        $stop->setTranslation('description', 'de', '');
        $stop->save();

        $seeder->runForSlug($slug);
        $seeder->runForSlug($slug);

        $this->assertDatabaseCount('journeys', 1);
        $this->assertSame($mediaIds, Media::orderBy('id')->pluck('id')->all());
        $this->assertSame($itemIds, JourneyContentItem::orderBy('id')->pluck('id')->all());
        $this->assertSame($galleryIds, JourneyGalleryImage::orderBy('id')->pluck('id')->all());
        $this->assertSame('Titre validé par le propriétaire', $journey->fresh()->getTranslation('title', 'fr', false));
        $this->assertSame('4321.00', collect($journey->fresh()->operating_cost_items)->firstWhere('key', 'item_owner_edit')['cost_egp']);
        $this->assertSame('', $stop->fresh()->getTranslation('description', 'de', false));
        $this->assertSame(ContentStatus::Draft, $journey->fresh()->status);
        $this->getJson('/api/public/journeys/'.$slug)->assertNotFound();
        $this->assertDatabaseCount('journey_bookings', 0);
    }

    public function test_default_seed_creates_only_three_translated_unbookable_official_drafts(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(DatabaseSeeder::class);
        $counts = [Journey::count(), JourneyContentItem::count(), JourneyGalleryImage::count(), Media::count()];
        $this->seed(DatabaseSeeder::class);
        $this->assertSame($counts, [Journey::count(), JourneyContentItem::count(), JourneyGalleryImage::count(), Media::count()]);
        $this->assertDatabaseCount('journeys', 3);
        $this->assertSame(0, Journey::query()->sitemapEligible()->count());
        $this->getJson('/api/public/journeys')->assertOk()->assertJsonCount(0, 'data');

        foreach (Journey::all() as $journey) {
            $this->assertSame(ContentStatus::Draft, $journey->status);
            $this->assertNull($journey->base_adult_price);
            $this->assertNull($journey->published_at);
            foreach (['title', 'short_description', 'overview', 'meta_title', 'meta_description', 'image_alt'] as $attribute) {
                foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
                    $this->assertNotEmpty($journey->getTranslation($attribute, $locale, false));
                }
            }
            foreach ($journey->contentItems as $item) {
                foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
                    $this->assertNotEmpty($item->getTranslation('title', $locale, false));
                    $this->assertNotEmpty($item->getTranslation('description', $locale, false));
                }
            }
            $this->getJson('/api/public/journeys/'.$journey->slug)->assertNotFound();
            $this->postJson('/api/public/journey-bookings', [
                'journey_id' => $journey->id,
                'full_name' => 'Example Traveler',
                'phone_country_code' => '+20',
                'phone_number' => '1001234567',
                'travel_date' => now()->addWeek()->toDateString(),
                'adults_count' => 1,
            ])->assertUnprocessable();
        }
        $this->assertDatabaseCount('journey_bookings', 0);
    }

    public function test_reseed_preserves_owner_prices_status_and_editorial_changes(): void
    {
        Storage::fake('filament_public');
        $this->seed(OfficialJourneySeeder::class);
        $journey = Journey::where('slug', 'cairo-day-trip-from-hurghada')->firstOrFail();
        $journey->setTranslation('title', 'fr', 'Titre choisi par le propriétaire');
        $journey->base_adult_price = '125.00';
        $journey->save();

        $this->seed(OfficialJourneySeeder::class);

        $this->assertSame('125.00', $journey->fresh()->base_adult_price);
        $this->assertSame('Titre choisi par le propriétaire', $journey->fresh()->getTranslation('title', 'fr'));
    }

    public function test_gallery_order_responsive_media_localized_navigation_and_dynamic_seo(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public', ['url' => '/storage/official-tour-verification']);
        config(['seo.localized_urls' => true, 'seo.public_base_url' => 'https://thevtravel.com']);
        $this->seed(DatabaseSeeder::class);
        $fixtures = [];
        foreach (Journey::all() as $journey) {
            $expected = match ($journey->slug) {
                'luxor-day-trip-from-hurghada' => ['karnak', 'valley-kings', 'hatshepsut', 'colossi'],
                'cairo-day-trip-from-hurghada' => ['giza', 'sphinx', 'grand-museum', 'museum'],
                default => ['balloon', 'karnak', 'valley-kings', 'hatshepsut', 'colossi'],
            };
            $this->assertSame(array_map(fn (string $key): string => 'official-'.$key.'-gallery-1600.webp', $expected), $journey->galleryImages->map(fn ($image): string => $image->getFirstMedia('image')->file_name)->all());
            $this->assertSame('official-'.$expected[0].'-cover-1600.webp', $journey->getFirstMedia('cover')->file_name);
            $journey->update(['status' => ContentStatus::Published]);
        }
        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $fixtures[$locale]['/journeys/filters'] = $this->getJson('/api/public/journeys/filters?lang='.$locale)->assertOk()->json();
            $fixtures[$locale]['/journeys'] = $this->getJson('/api/public/journeys?lang='.$locale)->assertOk()->json();
            $fixtures[$locale]['/pages/shared/sections'] = $this->getJson('/api/public/pages/shared/sections?lang='.$locale)->assertOk()->json();
            foreach ($fixtures[$locale]['/pages/shared/sections']['data']['sections'] as $section) {
                if ($section['section_key'] === 'header') {
                    $this->assertNotEmpty($section['data']['cta_text']);
                }
                if ($section['section_key'] === 'header_nav') {
                    $this->assertCount(6, $section['items']);
                    foreach ($section['items'] as $item) {
                        $this->assertNotEmpty($item['title']);
                    }
                }
            }
            foreach (Journey::all() as $journey) {
                $path = '/journeys/'.$journey->slug;
                $response = $this->getJson('/api/public'.$path.'?lang='.$locale)->assertOk()
                    ->assertJsonPath('data.seo.canonical_url', 'https://thevtravel.com/'.$locale.$path)
                    ->assertJsonPath('data.seo.is_indexable', true)
                    ->assertJsonCount(6, 'data.seo.alternates');
                $data = $response->json('data');
                $this->assertStringContainsString('640w', $data['image']['srcset']);
                $this->assertStringContainsString('960w', $data['image']['srcset']);
                $this->assertStringContainsString('1600w', $data['image']['srcset']);
                foreach ($data['gallery']['photos'] as $photo) {
                    $this->assertNotEmpty($photo['alt']);
                    $this->assertNotEmpty($photo['caption']);
                    $this->assertNotEmpty($photo['thumbnail_url']);
                    $this->assertNotEmpty($photo['credit']['license_url']);
                }
                $fixtures[$locale][$path] = $response->json();
            }
        }
        if ($path = getenv('OFFICIAL_TOUR_PREVIEW_FIXTURE')) {
            file_put_contents($path, json_encode($fixtures, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if ($mediaPath = getenv('OFFICIAL_TOUR_PREVIEW_MEDIA')) {
                app(Filesystem::class)->copyDirectory(Storage::disk('filament_public')->path(''), $mediaPath);
            }
        }
    }
}
