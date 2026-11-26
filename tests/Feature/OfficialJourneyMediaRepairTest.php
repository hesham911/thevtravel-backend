<?php

namespace Tests\Feature;

use App\Enums\ContentStatus;
use App\Models\Journey;
use App\Models\JourneyBooking;
use Database\Seeders\OfficialJourneySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class OfficialJourneyMediaRepairTest extends TestCase
{
    use RefreshDatabase;

    private const SLUG = 'luxor-day-trip-from-hurghada';

    private function seedJourneys(): Journey
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(OfficialJourneySeeder::class);

        return Journey::where('slug', self::SLUG)->firstOrFail();
    }

    public function test_restores_missing_associations_without_changing_journeys_bookings_or_other_media(): void
    {
        $journey = $this->seedJourneys();
        $journey->update(['status' => ContentStatus::Published, 'private_vehicle_cost_egp' => '7654.00']);
        $booking = JourneyBooking::factory()->for($journey)->create();
        $bookingBefore = $booking->fresh()->getRawOriginal();
        $journeysBefore = Journey::orderBy('id')->get()->map->getRawOriginal()->all();
        $journey->getFirstMedia('cover')->delete();
        foreach ($journey->galleryImages as $image) {
            $image->getFirstMedia('image')->delete();
        }
        $image = $journey->galleryImages->first();
        $image->setTranslation('alt', 'fr', 'Owner caption')->save();
        $galleryBefore = $journey->galleryImages()->get()->map->getRawOriginal()->all();
        $otherMediaBefore = Media::orderBy('id')->get()->map->getRawOriginal()->all();

        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);

        $this->assertSame($journeysBefore, Journey::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($bookingBefore, $booking->fresh()->getRawOriginal());
        $this->assertSame($galleryBefore, $journey->galleryImages()->get()->map->getRawOriginal()->all());
        $this->assertSame($otherMediaBefore, Media::whereIn('id', array_column($otherMediaBefore, 'id'))->orderBy('id')->get()->map->getRawOriginal()->all());
        $journey = $journey->fresh();
        $this->assertSame('official-karnak-cover-1600.webp', $journey->getFirstMedia('cover')->file_name);
        $this->assertSame(['official-karnak-gallery-1600.webp', 'official-valley-kings-gallery-1600.webp', 'official-hatshepsut-gallery-1600.webp', 'official-colossi-gallery-1600.webp'], $journey->galleryImages->map(fn ($row): string => $row->getFirstMedia('image')->file_name)->all());
        $this->assertDatabaseCount('media', 16);
        foreach (Media::whereNotIn('id', array_column($otherMediaBefore, 'id'))->get() as $media) {
            $this->assertFileExists($media->getPath());
            $this->assertSame(hash_file('sha256', database_path('seeders/assets/journeys/'.$media->file_name)), hash_file('sha256', $media->getPath()));
            foreach ($media->responsiveImages()->files as $file) {
                Storage::disk($media->disk)->assertExists($media->id.'/responsive-images/'.$file->fileName);
            }
            Storage::disk($media->disk)->assertExists($media->id.'/responsive-images/'.$media->getCustomProperty('thumbnail_file'));
        }
    }

    public function test_complete_media_and_files_are_unchanged_by_repair_and_normal_reseeding(): void
    {
        $this->seedJourneys();
        $before = Media::orderBy('id')->get()->map->getRawOriginal()->all();
        $disk = Storage::disk('filament_public');
        $files = collect($disk->allFiles())->mapWithKeys(fn (string $path): array => [$path => hash('sha256', $disk->get($path))])->all();

        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);
        $this->seed(OfficialJourneySeeder::class);
        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);

        $this->assertSame($before, Media::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($files, collect($disk->allFiles())->mapWithKeys(fn (string $path): array => [$path => hash('sha256', $disk->get($path))])->all());
    }

    public function test_restores_only_missing_proven_seed_files_and_preserves_custom_metadata_and_bytes(): void
    {
        $journey = $this->seedJourneys();
        $media = $journey->getFirstMedia('cover');
        $media->setCustomProperty('caption', ['en' => 'Owner caption']);
        $media->save();
        $before = $media->fresh()->getRawOriginal();
        $disk = Storage::disk($media->disk);
        $original = $media->getPathRelativeToRoot();
        $thumbnail = $media->id.'/responsive-images/'.$media->getCustomProperty('thumbnail_file');
        $variant = $media->id.'/responsive-images/'.$media->responsive_images['media_library_original']['urls'][0];
        $customVariant = $media->id.'/responsive-images/'.$media->responsive_images['media_library_original']['urls'][1];
        $disk->put($customVariant, 'owner customized bytes');
        $disk->delete([$original, $thumbnail, $variant]);

        $this->seed(OfficialJourneySeeder::class);

        $disk->assertExists([$original, $thumbnail, $variant]);
        $this->assertSame(hash_file('sha256', database_path('seeders/assets/journeys/official-karnak-cover-1600.webp')), hash('sha256', $disk->get($original)));
        $this->assertSame('owner customized bytes', $disk->get($customVariant));
        $this->assertSame($before, $media->fresh()->getRawOriginal());
        $this->assertDatabaseCount('media', 16);
    }

    public function test_preserves_owner_uploads_even_with_an_official_filename(): void
    {
        $journey = $this->seedJourneys();
        $media = $journey->addMedia(UploadedFile::fake()->image('official-karnak-cover-1600.webp'))->withCustomProperties(['caption' => ['en' => 'Owner image']])->toMediaCollection('cover');
        $image = $journey->galleryImages->first();
        $galleryMedia = $image->addMedia(UploadedFile::fake()->image('owner.jpg'))->toMediaCollection('image');
        $before = Media::orderBy('id')->get()->map->getRawOriginal()->all();
        $coverHash = hash_file('sha256', $media->getPath());
        $galleryHash = hash_file('sha256', $galleryMedia->getPath());

        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);
        $this->seed(OfficialJourneySeeder::class);

        $this->assertSame($before, Media::orderBy('id')->get()->map->getRawOriginal()->all());
        $this->assertSame($coverHash, hash_file('sha256', $media->getPath()));
        $this->assertSame($galleryHash, hash_file('sha256', $galleryMedia->getPath()));
    }

    public function test_does_not_restore_an_unidentifiable_missing_legacy_upload(): void
    {
        $journey = $this->seedJourneys();
        $media = $journey->getFirstMedia('cover');
        $media->forgetCustomProperty('official_source');
        $media->save();
        $before = $media->fresh()->getRawOriginal();
        Storage::disk($media->disk)->delete($media->getPathRelativeToRoot());

        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);

        Storage::disk($media->disk)->assertMissing($media->getPathRelativeToRoot());
        $this->assertSame($before, $media->fresh()->getRawOriginal());
        $this->assertDatabaseCount('media', 16);
    }

    public function test_repairs_legacy_derivatives_only_when_original_bytes_match_and_keeps_custom_references(): void
    {
        $journey = $this->seedJourneys();
        $media = $journey->getFirstMedia('cover');
        $media->forgetCustomProperty('official_source');
        $media->setCustomProperty('thumbnail_file', 'owner-thumbnail.webp');
        $media->save();
        $before = $media->fresh()->getRawOriginal();
        $disk = Storage::disk($media->disk);
        $variant = $media->id.'/responsive-images/'.$media->responsive_images['media_library_original']['urls'][0];
        $disk->delete($variant);

        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);

        $disk->assertExists($variant);
        $disk->assertMissing($media->id.'/responsive-images/owner-thumbnail.webp');
        $this->assertSame($before, $media->fresh()->getRawOriginal());
    }

    public function test_repairs_missing_gallery_rows_and_does_not_recreate_them_on_rerun(): void
    {
        $journey = $this->seedJourneys();
        $journey->galleryImages()->where('sort_order', 4)->firstOrFail()->delete();

        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);
        app(OfficialJourneySeeder::class)->repairMediaForSlug(self::SLUG);

        $this->assertCount(4, $journey->fresh()->galleryImages);
        $this->assertDatabaseCount('media', 16);
    }
}
