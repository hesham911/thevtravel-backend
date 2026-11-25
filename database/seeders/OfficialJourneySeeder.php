<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Enums\JourneyContentGroup;
use App\Models\Destination;
use App\Models\Journey;
use App\Models\JourneyContentItem;
use App\Models\JourneyGalleryImage;
use App\Support\Content\Import\SeededTranslations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\ResponsiveImages\ResponsiveImage;
use Spatie\MediaLibrary\Support\PathGenerator\PathGeneratorFactory;

class OfficialJourneySeeder extends Seeder
{
    public function __construct(private readonly SeededTranslations $translations = new SeededTranslations) {}

    public function run(): void
    {
        $this->seedTours();
    }

    /** Import a single approved official tour without touching other tours. */
    public function runForSlug(string $slug): void
    {
        $this->seedTours($slug);
    }

    private function seedTours(?string $slug = null): void
    {
        $tours = json_decode(file_get_contents(database_path('data/official-journeys.json')), true, flags: JSON_THROW_ON_ERROR);
        $assets = json_decode(file_get_contents(database_path('data/official-journey-images.json')), true, flags: JSON_THROW_ON_ERROR);

        if ($slug !== null && ! in_array($slug, array_column($tours, 'slug'), true)) {
            throw new \InvalidArgumentException("No approved official tour for [{$slug}].");
        }

        foreach ($tours as $position => $tour) {
            if ($slug !== null && $tour['slug'] !== $slug) {
                continue;
            }

            if ($slug !== null) {
                $this->validateTourAssets($tour, $assets);
            }

            $destination = Destination::withTrashed()->firstOrCreate(['slug' => $tour['destination']], [
                'name' => $tour['destination'] === 'cairo'
                    ? ['en' => 'Cairo', 'fr' => 'Le Caire', 'de' => 'Kairo', 'ru' => 'Каир', 'zh' => '开罗', 'uk' => 'Каїр']
                    : ['en' => 'Luxor', 'fr' => 'Louxor', 'de' => 'Luxor', 'ru' => 'Луксор', 'zh' => '卢克索', 'uk' => 'Луксор'],
                'status' => ContentStatus::Published,
                'sort_order' => $position + 1,
            ]);
            $attributes = array_intersect_key($tour, array_flip((new Journey)->getTranslatableAttributes()));
            $journey = Journey::withTrashed()->firstOrCreate(['slug' => $tour['slug']], [
                ...$attributes,
                ...$this->initialPricing($tour['slug']),
                'destination_id' => $destination->id,
                'country_code' => 'EG',
                'base_adult_price' => null,
                'currency' => 'USD',
                'guide_languages' => [],
                'tags' => [],
                'status' => ContentStatus::Draft,
                'sort_order' => $position + 1,
            ]);
            $this->seedTranslations($journey, $attributes);

            foreach ([
                'features' => JourneyContentGroup::Feature,
                'itinerary_stops' => JourneyContentGroup::ItineraryStop,
                'included_items' => JourneyContentGroup::Included,
                'good_to_know_items' => JourneyContentGroup::GoodToKnow,
            ] as $key => $group) {
                foreach ($tour[$key] as $item) {
                    $row = JourneyContentItem::firstOrCreate([
                        'journey_id' => $journey->id,
                        'group' => $group,
                        'sort_order' => $item['sort_order'],
                    ], ['title' => $item['title'], 'description' => $item['description']]);
                    $this->seedTranslations($row, array_intersect_key($item, array_flip(['title', 'description'])));
                }
            }

            foreach ($tour['gallery'] as $index => $photo) {
                $asset = $assets[$photo['asset']];
                // Generated candidates require an explicit owner approval in the manifest.
                if (! $asset['approved']) {
                    continue;
                }
                $path = database_path('seeders/assets/journeys/'.$asset['file']);
                if (! is_file($path)) {
                    throw new \RuntimeException('Missing approved journey image: '.$path);
                }
                if ($index === 0) {
                    $coverAsset = [...$asset, 'variants' => $asset['cover_variants']];
                    $this->attach($journey, 'cover', database_path('seeders/assets/journeys/'.$asset['cover_file']), $coverAsset, $photo['caption']);
                }
                $image = JourneyGalleryImage::firstOrCreate([
                    'journey_id' => $journey->id, 'sort_order' => $photo['sort_order'],
                ], ['alt' => $photo['alt']]);
                $this->seedTranslations($image, ['alt' => $photo['alt']]);
                $this->attach($image, 'image', $path, $asset, $photo['caption']);
            }
        }
    }

    /**
     * Approved reference defaults belong only to a newly created Luxor tour.
     * Supplying them at creation also preserves deliberately cleared owner
     * configuration on every subsequent content or full-database reseed.
     *
     * @return array<string, mixed>
     */
    private function initialPricing(string $slug): array
    {
        if ($slug !== 'luxor-day-trip-from-hurghada') {
            return [];
        }

        return [
            'operating_cost_items' => [
                [
                    'key' => 'permit_cost_per_traveler_egp',
                    'label' => ['en' => 'Attraction permits', 'ar' => 'تصاريح المزارات'],
                    'cost_egp' => '2500.00',
                    'basis' => 'per_traveler',
                    'applicability' => 'both',
                    'enabled' => true,
                ],
                [
                    'key' => 'meal_cost_per_traveler_egp',
                    'label' => ['en' => 'Lunch', 'ar' => 'الغداء'],
                    'cost_egp' => '500.00',
                    'basis' => 'per_traveler',
                    'applicability' => 'both',
                    'enabled' => true,
                ],
                [
                    'key' => 'guide_cost_egp',
                    'label' => ['en' => 'Tour guide', 'ar' => 'المرشد السياحي'],
                    'cost_egp' => '3000.00',
                    'basis' => 'per_departure',
                    'applicability' => 'both',
                    'enabled' => true,
                ],
            ],
            'private_vehicle_cost_egp' => '6000.00',
            'microbus_cost_egp' => '9000.00',
            'passenger_markups' => [1 => '40.00', 2 => '35.00', 3 => '30.00', 4 => '25.00', 5 => '24.00', 6 => '23.00', 7 => '22.00', 8 => '20.00'],
        ];
    }

    /**
     * Fail before importing a scoped tour if any approved media is missing.
     *
     * @param  array<string, mixed>  $tour
     * @param  array<string, array<string, mixed>>  $assets
     */
    private function validateTourAssets(array $tour, array $assets): void
    {
        foreach ($tour['gallery'] as $index => $photo) {
            $asset = $assets[$photo['asset']];

            if (! $asset['approved']) {
                throw new \RuntimeException('Unapproved journey image: '.$photo['asset']);
            }

            $files = [$asset['file'], $asset['thumbnail']['file'], ...array_column($asset['variants'], 'file')];

            if ($index === 0) {
                $files = [...$files, $asset['cover_file'], ...array_column($asset['cover_variants'], 'file')];
            }

            foreach (array_unique($files) as $file) {
                if (! is_file(database_path('seeders/assets/journeys/'.$file))) {
                    throw new \RuntimeException('Missing approved journey image: '.$file);
                }
            }
        }
    }

    /** @param array<string, array<string, string>> $attributes */
    private function seedTranslations(Model $model, array $attributes): void
    {
        if ($model->wasRecentlyCreated) {
            $this->translations->markCreated($model, $attributes);

            return;
        }
        foreach ($attributes as $attribute => $values) {
            $this->translations->fillOnce($model, $attribute, $values);
        }
        if ($model->isDirty()) {
            $model->save();
        }
    }

    /**
     * @param  array<string, mixed>  $asset
     * @param  array<string, string>  $caption
     */
    private function attach(Model&HasMedia $model, string $collection, string $path, array $asset, array $caption): void
    {
        if (! $model->hasMedia($collection)) {
            $dimensions = getimagesize($path);
            $media = $model->addMedia($path)->preservingOriginal()->withCustomProperties([
                'caption' => $caption,
                'width' => $dimensions[0],
                'height' => $dimensions[1],
                'credit' => [
                    'author' => $asset['author'],
                    'source_url' => $asset['source_url'],
                    'license' => $asset['license'],
                    'license_url' => $asset['license_url'],
                    'changes' => $asset['changes'],
                ],
            ])->toMediaCollection($collection);
            $directory = PathGeneratorFactory::create($media)->getPathForResponsiveImages($media);
            $thumbnail = $asset['thumbnail'];
            $thumbnailName = pathinfo($media->file_name, PATHINFO_FILENAME).'___media_library_original_160_100.webp';
            Storage::disk($media->disk)->put($directory.$thumbnailName, file_get_contents(database_path('seeders/assets/journeys/'.$thumbnail['file'])));
            $media->setCustomProperty('thumbnail_file', $thumbnailName);
            $media->save();
            foreach ($asset['variants'] as $variant) {
                $fileName = pathinfo($media->file_name, PATHINFO_FILENAME).'___media_library_original_'.$variant['width'].'_'.$variant['height'].'.webp';
                Storage::disk($media->disk)->put($directory.$fileName, file_get_contents(database_path('seeders/assets/journeys/'.$variant['file'])));
                ResponsiveImage::register($media, $fileName, 'media_library_original');
            }
        }
    }
}
