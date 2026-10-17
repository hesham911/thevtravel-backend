<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\ServiceCategory;
use App\Services\Media\MediaUploadService;
use Database\Seeders\HomeSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Home `technology_banner` slider: each PageSectionItem row is one slide
 * carrying TWO independent uploads — the small foreground visual in the
 * row's `image` collection (unchanged from before) and the large slide
 * background in the new `background_image` collection
 * (ContentItemFields::BACKGROUND_IMAGE). The generic `icon` text slug is no
 * longer offered for these rows, and the public API exposes both images as
 * `image_url` / `background_image_url`, the background null until an admin
 * uploads one — never falling back to the foreground.
 */
class TechnologyBannerSlidesTest extends TestCase
{
    use RefreshDatabase;

    /** A 1x1, 2-frame looping GIF89a — a real animation, not a GD still. */
    private const ANIMATED_GIF_HEX =
        '474946383961'.'01000100800000'.'000000ffffff'
        .'21ff0b4e45545343415045322e30030100000000'
        .'21f904000a000000'.'2c00000000010001000002024401'.'00'
        .'21f904000a000000'.'2c00000000010001000002024401'.'00'
        .'3b';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function section(string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();

        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }

    /** The seeded "Technology Solutions" slide — an existing row created before the background slot existed. */
    private function seededSlide(): PageSectionItem
    {
        $items = $this->section('technology_banner')->items()->ordered()->get();

        $this->assertCount(1, $items);

        return $items[0];
    }

    private function animatedGif(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, hex2bin(self::ANIMATED_GIF_HEX));
    }

    /**
     * Submits the technology banner repeater the way the browser does (see
     * SectionItemsRepeaterTest::saveItems), with `image` and/or
     * `background_image` uploads going through Livewire's temporary-upload
     * path into the row's matching media collection.
     *
     * Every row is given an absolute `link` unless the caller sets one: the
     * seeded slide carries the frontend route "/services/technology-solutions",
     * which the repeater's `url`-validated link input rejects, so an untouched
     * seeded row could not be saved at all.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function saveSlides(Admin $admin, array $items): void
    {
        $component = Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('technology_banner')->getRouteKey()]);

        $current = $component->get('data.items') ?? [];
        $state = [];
        $uploads = [];

        foreach ($items as $index => $item) {
            $key = isset($item['__record']) ? "record-{$item['__record']}" : "new-{$index}";
            unset($item['__record']);
            $item += ['link' => 'https://example.com/services/technology-solutions'];

            foreach (['image', 'background_image'] as $slot) {
                if (array_key_exists($slot, $item)) {
                    $uploads["items.{$key}.{$slot}"] = $item[$slot];
                    $item[$slot] = [];
                }
            }

            $state[$key] = array_replace($current[$key] ?? [], $item);
        }

        $component->set('data.items', $state);

        if ($uploads !== []) {
            $component->fillForm($uploads);
        }

        $component->call('save')->assertHasNoFormErrors();
    }

    /** @return array<string, mixed> The first technology banner slide as the public Home endpoint returns it. */
    private function firstSlideFromApi(): array
    {
        ServiceCategory::factory()->create();

        $slides = $this->getJson('/api/home?lang=en')->assertOk()->json('data.technology_banner');

        $this->assertNotEmpty($slides);

        return $slides[0];
    }

    // ─── The form ────────────────────────────────────────────────────────────

    public function test_the_seeded_slide_loads_with_both_image_slots_and_no_icon_input(): void
    {
        $slide = $this->seededSlide();

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('technology_banner')->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('items')
            ->assertFormFieldExists('items.record-'.$slide->id.'.image')
            ->assertFormFieldExists('items.record-'.$slide->id.'.background_image')
            ->assertFormFieldDoesNotExist('items.record-'.$slide->id.'.icon_image');

        $row = $component->get('data.items')["record-{$slide->id}"];

        $this->assertSame('Technology Solutions', $row['title']['en']);
        $this->assertSame([], $row['background_image'] ?? [], 'An existing slide has no background until an admin uploads one.');
    }

    public function test_the_icon_slug_is_hidden_for_technology_banner_but_still_offered_to_other_sections(): void
    {
        $slide = $this->seededSlide();
        $admin = $this->superAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('technology_banner')->getRouteKey()])
            ->assertFormFieldIsHidden('items.record-'.$slide->id.'.icon');

        $partner = $this->section('partners')->items()->ordered()->firstOrFail();

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('partners')->getRouteKey()])
            ->assertFormFieldIsVisible('items.record-'.$partner->id.'.icon');
    }

    public function test_both_slide_image_slots_use_the_shared_gif_enabled_image_validation(): void
    {
        $slide = $this->seededSlide();
        $expected = config('media.image_mime_types');
        $this->assertContains('image/gif', $expected);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('technology_banner')->getRouteKey()]);

        foreach (['image', 'background_image'] as $slot) {
            $component->assertFormFieldExists("items.record-{$slide->id}.{$slot}", 'form', function (SpatieMediaLibraryFileUpload $field) use ($slot, $expected): bool {
                $this->assertSame($expected, $field->getAcceptedFileTypes(), "Slot {$slot} must inherit config('media.image_mime_types').");
                $this->assertSame(config('media.max_image_size_kb'), $field->getMaxSize(), "Slot {$slot} must keep the shared size limit.");
                $this->assertSame($slot, $field->getCollection(), "Slot {$slot} must bind to its own media collection.");

                return true;
            });
        }
    }

    // ─── Saving ──────────────────────────────────────────────────────────────

    public function test_a_background_image_can_be_uploaded_to_the_existing_slide_without_touching_its_foreground(): void
    {
        $slide = $this->seededSlide();
        app(MediaUploadService::class)->upload($slide, UploadedFile::fake()->image('foreground.png', 100, 100), 'image');
        $foregroundId = $slide->fresh()->getFirstMedia('image')->id;

        $this->saveSlides($this->superAdmin(), [
            [
                '__record' => $slide->id,
                'title' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
                'status' => ContentStatus::Published->value,
                'background_image' => [UploadedFile::fake()->image('slide-bg.jpg', 1200, 600)],
            ],
        ]);

        $slide->refresh();
        $this->assertSame(1, $slide->getMedia('background_image')->count());
        $this->assertSame('filament_public', $slide->getFirstMedia('background_image')->disk);
        $this->assertStringEndsWith('.jpg', $slide->getFirstMedia('background_image')->file_name);
        $this->assertSame($foregroundId, $slide->getFirstMedia('image')->id, 'Uploading a background must not replace or drop the foreground.');
        $this->assertSame('Technology Solutions', $slide->getTranslation('title', 'en'));
    }

    public function test_replacing_the_foreground_image_leaves_the_background_untouched(): void
    {
        $slide = $this->seededSlide();
        $uploads = app(MediaUploadService::class);
        $uploads->upload($slide, UploadedFile::fake()->image('old-foreground.png', 100, 100), 'image');
        $uploads->upload($slide, UploadedFile::fake()->image('bg.jpg', 1200, 600), 'background_image');
        $slide->refresh();
        $oldForegroundId = $slide->getFirstMedia('image')->id;
        $backgroundId = $slide->getFirstMedia('background_image')->id;

        $this->saveSlides($this->superAdmin(), [
            [
                '__record' => $slide->id,
                'status' => ContentStatus::Published->value,
                'image' => [UploadedFile::fake()->image('new-foreground.png', 100, 100)],
            ],
        ]);

        $slide->refresh();
        $this->assertSame(1, $slide->getMedia('image')->count(), 'Single-file collection keeps exactly one foreground.');
        $this->assertNotSame($oldForegroundId, $slide->getFirstMedia('image')->id);
        $this->assertStringEndsWith('.png', $slide->getFirstMedia('image')->file_name);
        $this->assertSame($backgroundId, $slide->getFirstMedia('background_image')->id);
    }

    public function test_removing_the_background_image_leaves_the_foreground_untouched(): void
    {
        $slide = $this->seededSlide();
        $uploads = app(MediaUploadService::class);
        $uploads->upload($slide, UploadedFile::fake()->image('foreground.png', 100, 100), 'image');
        $uploads->upload($slide, UploadedFile::fake()->image('bg.jpg', 1200, 600), 'background_image');
        $foregroundId = $slide->fresh()->getFirstMedia('image')->id;

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('technology_banner')->getRouteKey()]);

        $items = $component->get('data.items');
        $this->assertNotEmpty($items["record-{$slide->id}"]['background_image'], 'The background must hydrate into its slot.');
        $items["record-{$slide->id}"]['background_image'] = [];
        $items["record-{$slide->id}"]['link'] = 'https://example.com/services/technology-solutions';

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $slide->refresh();
        $this->assertNull($slide->getFirstMedia('background_image'));
        $this->assertSame($foregroundId, $slide->getFirstMedia('image')?->id);
    }

    public function test_a_gif_can_be_uploaded_to_both_slots(): void
    {
        $slide = $this->seededSlide();

        $this->saveSlides($this->superAdmin(), [
            [
                '__record' => $slide->id,
                'status' => ContentStatus::Published->value,
                'image' => [$this->animatedGif('foreground.gif')],
                'background_image' => [$this->animatedGif('background.gif')],
            ],
        ]);

        $slide->refresh();

        foreach (['image', 'background_image'] as $collection) {
            $media = $slide->getFirstMedia($collection);

            $this->assertNotNull($media, "GIF was rejected for {$collection}.");
            $this->assertSame('image/gif', $media->mime_type);
            $this->assertStringEndsWith('.gif', $media->file_name);
            $this->assertSame(
                hex2bin(self::ANIMATED_GIF_HEX),
                Storage::disk('filament_public')->get($media->getPathRelativeToRoot()),
                "The animated GIF in {$collection} must be stored as uploaded, not flattened.",
            );
        }
    }

    public function test_a_new_slide_can_be_added_with_both_images(): void
    {
        $existing = $this->seededSlide();
        $admin = $this->superAdmin();

        $this->saveSlides($admin, [
            ['__record' => $existing->id, 'status' => ContentStatus::Published->value],
            [
                'title' => ['en' => 'Cloud Hosting', 'ar' => 'الاستضافة السحابية'],
                'description' => ['en' => 'Scalable infrastructure.', 'ar' => 'بنية تحتية قابلة للتوسع.'],
                'status' => ContentStatus::Published->value,
                'image' => [UploadedFile::fake()->image('cloud-fg.png', 100, 100)],
                'background_image' => [UploadedFile::fake()->image('cloud-bg.webp', 1200, 600)],
            ],
        ]);

        $slide = PageSectionItem::query()
            ->where('page_section_id', $this->section('technology_banner')->id)
            ->whereJsonContains('title->en', 'Cloud Hosting')
            ->firstOrFail();

        $this->assertSame(2, $slide->sort_order);
        $this->assertNull($slide->icon, 'A slide never gets an icon slug.');
        $this->assertSame('image/png', $slide->getFirstMedia('image')?->mime_type);
        $this->assertSame('image/webp', $slide->getFirstMedia('background_image')?->mime_type);
    }

    // ─── Backward compatibility ──────────────────────────────────────────────

    public function test_saving_the_repeater_leaves_a_stored_icon_slug_and_existing_image_untouched(): void
    {
        $slide = $this->seededSlide();
        // A legacy row saved while the icon slug was still editable.
        $slide->forceFill(['icon' => 'legacy-icon'])->save();
        app(MediaUploadService::class)->upload($slide, UploadedFile::fake()->image('existing.png', 100, 100), 'image');
        $imageId = $slide->fresh()->getFirstMedia('image')->id;

        $this->saveSlides($this->superAdmin(), [
            [
                '__record' => $slide->id,
                'title' => ['en' => 'Technology Solutions (edited)', 'ar' => 'الحلول التقنية'],
                'status' => ContentStatus::Published->value,
            ],
        ]);

        $slide->refresh();
        $this->assertSame('legacy-icon', $slide->icon, 'Hiding the input must not wipe stored icon data.');
        $this->assertSame('Technology Solutions (edited)', $slide->getTranslation('title', 'en'));
        $this->assertSame($imageId, $slide->getFirstMedia('image')->id);
        $this->assertNull($slide->getFirstMedia('background_image'));
    }

    // ─── The public API ──────────────────────────────────────────────────────

    public function test_the_api_returns_null_background_for_an_existing_slide_and_never_falls_back_to_the_foreground(): void
    {
        $slide = $this->seededSlide();
        app(MediaUploadService::class)->upload($slide, UploadedFile::fake()->image('foreground.png', 100, 100), 'image');

        $item = $this->firstSlideFromApi();

        $this->assertSame(
            ['id', 'title', 'subtitle', 'value', 'description', 'points_label', 'points', 'icon', 'link', 'icon_image_url', 'icon_image_active_url', 'image_url', 'background_image_url'],
            array_keys($item),
        );
        $this->assertSame('Technology Solutions', $item['title']);
        $this->assertStringEndsWith('/foreground.png', $item['image_url']);
        $this->assertNull($item['background_image_url']);
    }

    public function test_the_api_returns_both_images_once_a_background_is_uploaded(): void
    {
        $slide = $this->seededSlide();
        $uploads = app(MediaUploadService::class);
        $uploads->upload($slide, UploadedFile::fake()->image('foreground.png', 100, 100), 'image');
        $uploads->upload($slide, $this->animatedGif('slide-bg.gif'), 'background_image');

        $item = $this->firstSlideFromApi();

        $this->assertStringStartsWith('http', $item['image_url']);
        $this->assertStringEndsWith('/foreground.png', $item['image_url']);
        $this->assertStringStartsWith('http', $item['background_image_url']);
        $this->assertStringEndsWith('/slide-bg.gif', $item['background_image_url']);
        $this->assertNotSame($item['image_url'], $item['background_image_url']);
    }

    public function test_the_generic_sections_endpoint_exposes_the_background_too(): void
    {
        $slide = $this->seededSlide();
        app(MediaUploadService::class)->upload($slide, UploadedFile::fake()->image('bg.jpg', 1200, 600), 'background_image');

        $sections = collect($this->getJson('/api/public/pages/home?lang=en')->assertOk()->json('data.sections'))->keyBy('section_key');
        $item = $sections['technology_banner']['items'][0];

        $this->assertStringEndsWith('/bg.jpg', $item['background_image_url']);
        $this->assertNull($item['image_url']);
    }
}
