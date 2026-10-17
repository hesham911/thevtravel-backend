<?php

namespace Tests\Feature\Landing;

use App\Models\Service;
use App\Models\ServiceCategory;
use Database\Seeders\ServicesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

class ServicesSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
    }

    public function test_seeds_four_categories(): void
    {
        $this->seed(ServicesSeeder::class);

        $this->assertSame(4, ServiceCategory::count());
    }

    public function test_technology_solutions_includes_ai_solutions(): void
    {
        $this->seed(ServicesSeeder::class);

        $category = ServiceCategory::where('key', 'technology-solutions')->firstOrFail();

        $this->assertSame(9, $category->services()->count());
        $this->assertTrue($category->services()->get()->contains(fn (Service $service): bool => $service->getTranslation('title', 'en') === 'AI Solutions'
        ));
    }

    public function test_every_category_gets_a_placeholder_image_for_the_hero_slider(): void
    {
        $this->seed(ServicesSeeder::class);

        ServiceCategory::all()->each(function (ServiceCategory $category): void {
            $this->assertTrue($category->hasMedia('image'), "{$category->key} has no image");
            $this->assertSame("{$category->key}-placeholder.svg", $category->getFirstMedia('image')->file_name);
        });
    }

    public function test_placeholder_image_does_not_replace_an_admin_uploaded_image(): void
    {
        $this->seed(ServicesSeeder::class);

        $category = ServiceCategory::where('key', 'technology-solutions')->firstOrFail();
        $category->addMedia(UploadedFile::fake()->image('real-upload.png'))->toMediaCollection('image');

        $this->seed(ServicesSeeder::class);

        $category->refresh();

        $this->assertSame(1, $category->getMedia('image')->count());
        $this->assertSame('real-upload.png', $category->getFirstMedia('image')->file_name);
    }

    public function test_is_idempotent(): void
    {
        $this->seed(ServicesSeeder::class);
        $countBefore = Service::count();
        $mediaBefore = Media::count();

        $this->seed(ServicesSeeder::class);

        $this->assertSame($countBefore, Service::count());
        $this->assertSame($mediaBefore, Media::count());
    }

    // ── Service block images (Services page) ───────────────────────────────

    public function test_every_service_gets_a_placeholder_image_on_the_public_disk(): void
    {
        $this->seed(ServicesSeeder::class);

        Service::all()->each(function (Service $service): void {
            $title = $service->getTranslation('title', 'en');

            $this->assertTrue($service->hasMedia('image'), "{$title} has no image");
            $this->assertSame('filament_public', $service->getFirstMedia('image')->disk);
            $this->assertStringEndsWith('-placeholder.svg', $service->getFirstMedia('image')->file_name);
        });

        $web = Service::query()->where('title->en', 'Web & Mobile Development')->firstOrFail();
        $this->assertSame('technology-solutions-web-mobile-development-placeholder.svg', $web->getFirstMedia('image')->file_name);
    }

    public function test_service_placeholder_image_does_not_replace_an_admin_uploaded_image(): void
    {
        $this->seed(ServicesSeeder::class);

        $service = Service::query()->where('title->en', 'Web & Mobile Development')->firstOrFail();
        $service->addMedia(UploadedFile::fake()->image('real-service-upload.png'))->toMediaCollection('image');

        $this->seed(ServicesSeeder::class);

        $service->refresh();

        $this->assertSame(1, $service->getMedia('image')->count());
        $this->assertSame('real-service-upload.png', $service->getFirstMedia('image')->file_name);
    }
}
