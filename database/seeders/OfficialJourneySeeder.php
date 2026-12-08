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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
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

    /** Restore media only; never reseed an existing journey's content or pricing. */
    public function repairMediaForSlug(string $slug): void
    {
        $tours = json_decode(file_get_contents(database_path('data/official-journeys.json')), true, flags: JSON_THROW_ON_ERROR);
        $assets = json_decode(file_get_contents(database_path('data/official-journey-images.json')), true, flags: JSON_THROW_ON_ERROR);
        $tour = collect($tours)->firstWhere('slug', $slug);
        if ($tour === null) {
            throw new \InvalidArgumentException("No approved official tour for [{$slug}].");
        }
        $this->validateTourAssets($tour, $assets);

        DB::transaction(function () use ($slug, $tour, $assets): void {
            $journey = Journey::where('slug', $slug)->lockForUpdate()->firstOrFail();
            foreach ($tour['gallery'] as $index => $photo) {
                $asset = $assets[$photo['asset']];
                if ($index === 0) {
                    $this->attach($journey, 'cover', database_path('seeders/assets/journeys/'.$asset['cover_file']), [...$asset, 'variants' => $asset['cover_variants']], $photo['caption']);
                }
                $image = $journey->galleryImages()->firstOrCreate(['sort_order' => $photo['sort_order']], ['alt' => $photo['alt']]);
                $this->attach($image, 'image', database_path('seeders/assets/journeys/'.$asset['file']), $asset, $photo['caption']);
            }
        });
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
     * Approved reference defaults belong only to newly created Luxor tours.
     * Supplying them at creation also preserves deliberately cleared owner
     * configuration on every subsequent content or full-database reseed.
     *
     * @return array<string, mixed>
     */
    private function initialPricing(string $slug): array
    {
        if (! in_array($slug, ['luxor-day-trip-from-hurghada', 'luxor-balloon-tour-from-hurghada'], true)) {
            return [];
        }

        $pricing = [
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
            'guide_service_item_key' => 'guide_cost_egp',
            'passenger_markups' => [1 => '40.00', 2 => '35.00', 3 => '30.00', 4 => '25.00', 5 => '24.00', 6 => '23.00', 7 => '22.00', 8 => '20.00'],
        ];

        if ($slug === 'luxor-balloon-tour-from-hurghada') {
            $pricing['operating_cost_items'][] = [
                'key' => 'balloon_activity',
                'label' => ['en' => 'Balloon activity', 'ar' => 'رحلة المنطاد'],
                'cost_egp' => '500.00',
                'basis' => 'per_traveler',
                'applicability' => 'both',
                'enabled' => true,
            ];
        }

        return $pricing;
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
        DB::transaction(function () use ($model, $collection, $path, $asset, $caption): void {
            $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $model->unsetRelation('media');
            $media = $model->getFirstMedia($collection);
            if ($media !== null) {
                $this->restoreMissingFiles($media, $path, $asset);

                return;
            }
            $dimensions = getimagesize($path);
            $media = $model->addMedia($path)->preservingOriginal()->withCustomProperties([
                'official_source' => ['file' => basename($path), 'sha256' => hash_file('sha256', $path)],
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
            $this->copyMissingFile($media->disk, $directory.$thumbnailName, database_path('seeders/assets/journeys/'.$thumbnail['file']));
            $media->setCustomProperty('thumbnail_file', $thumbnailName);
            $media->save();
            foreach ($asset['variants'] as $variant) {
                $fileName = pathinfo($media->file_name, PATHINFO_FILENAME).'___media_library_original_'.$variant['width'].'_'.$variant['height'].'.webp';
                $this->copyMissingFile($media->disk, $directory.$fileName, database_path('seeders/assets/journeys/'.$variant['file']));
                ResponsiveImage::register($media, $fileName, 'media_library_original');
            }
        });
    }

    /** @param array<string, mixed> $asset */
    private function restoreMissingFiles(Media $media, string $source, array $asset): void
    {
        if ($media->file_name !== basename($source)) {
            return;
        }
        $disk = Storage::disk($media->disk);
        $original = $media->getPathRelativeToRoot();
        $hash = hash_file('sha256', $source);
        if ($disk->exists($original)) {
            if (hash('sha256', $disk->get($original)) !== $hash) {
                return;
            }
        } elseif ($media->getCustomProperty('official_source') === ['file' => basename($source), 'sha256' => $hash]) {
            $this->copyMissingFile($media->disk, $original, $source);
        } else {
            // An absent legacy upload cannot be identified safely by filename alone.
            return;
        }

        $directory = PathGeneratorFactory::create($media)->getPathForResponsiveImages($media);
        $stem = pathinfo($media->file_name, PATHINFO_FILENAME).'___media_library_original_';
        $thumbnail = $stem.'160_100.webp';
        if ($media->getCustomProperty('thumbnail_file') === $thumbnail) {
            $this->copyMissingFile($media->disk, $directory.$thumbnail, database_path('seeders/assets/journeys/'.$asset['thumbnail']['file']));
        }
        foreach ($asset['variants'] as $variant) {
            $name = $stem.$variant['width'].'_'.$variant['height'].'.webp';
            if (in_array($name, $media->responsive_images['media_library_original']['urls'] ?? [], true)) {
                $this->copyMissingFile($media->disk, $directory.$name, database_path('seeders/assets/journeys/'.$variant['file']));
            }
        }
    }

    private function copyMissingFile(string $diskName, string $destination, string $source): void
    {
        $disk = Storage::disk($diskName);
        if (! $disk->exists($destination) && ! $disk->put($destination, file_get_contents($source))) {
            throw new \RuntimeException('Could not restore official journey image: '.$destination);
        }
    }
}
