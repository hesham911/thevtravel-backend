<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\ServiceCategoryResource\Pages\CreateServiceCategory;
use App\Filament\Resources\ServiceCategoryResource\Pages\EditServiceCategory;
use App\Filament\Resources\ServiceCategoryResource\Pages\ListServiceCategories;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Filament\Resources\ServiceResource\Pages\ListServices;
use App\Http\Resources\Api\Public\Landing\ServiceCategoryImagesResource;
use App\Models\Admin;
use App\Models\Service;
use App\Models\ServiceCategory;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Home hero slider and the "Our Services" cards are the real Service
 * Categories, so everything they need — localized title, one image per
 * slot (hero / vector), publishing, ordering, and the assigned Services —
 * must be manageable from the Service Categories / Services dashboards,
 * never from Website Content. The Home technology-banner slider's
 * background/foreground are NOT category images (they belong to that
 * section's own slide rows), so the category form never offers them.
 */
class ServiceCategoryResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);

        Storage::fake('public');
        Storage::fake('filament_public');
    }

    private function contentManager(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('content_manager');

        return $admin;
    }

    /** The two collections that were wrongly offered on the category form and now belong to the technology banner's slide rows. */
    private const WITHDRAWN_SLIDER_SLOTS = ['service_category_slider_background', 'service_category_slider_foreground'];

    /** @return array<int, string> */
    private function categorySlots(): array
    {
        return [
            ServiceCategory::MEDIA_HERO_IMAGE,
            ServiceCategory::MEDIA_VECTOR,
        ];
    }

    public function test_edit_form_exposes_exactly_the_two_image_slots(): void
    {
        $category = ServiceCategory::factory()->create();

        $component = Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('name.en')
            ->assertFormFieldExists('name.ar')
            ->assertFormFieldExists(ServiceCategory::MEDIA_HERO_IMAGE)
            ->assertFormFieldExists(ServiceCategory::MEDIA_VECTOR)
            // Neither the legacy upload, the withdrawn "card image" slot, nor
            // the technology-banner slider slots that never belonged here.
            ->assertFormFieldDoesNotExist('image')
            ->assertFormFieldDoesNotExist('service_category_card_image')
            ->assertFormFieldDoesNotExist('service_category_slider_background')
            ->assertFormFieldDoesNotExist('service_category_slider_foreground')
            ->assertFormFieldExists('status')
            ->assertFormFieldExists('sort_order')
            ->assertFormFieldExists('key');

        $this->assertSame($this->categorySlots(), $this->uploadFieldNames($component), 'Exactly two upload fields, hero then vector.');
    }

    public function test_create_form_exposes_exactly_the_two_image_slots(): void
    {
        $component = Livewire::actingAs($this->contentManager(), 'admin')
            ->test(CreateServiceCategory::class)
            ->assertOk()
            ->assertFormFieldExists(ServiceCategory::MEDIA_HERO_IMAGE)
            ->assertFormFieldExists(ServiceCategory::MEDIA_VECTOR)
            ->assertFormFieldDoesNotExist('service_category_slider_background')
            ->assertFormFieldDoesNotExist('service_category_slider_foreground');

        $this->assertSame($this->categorySlots(), $this->uploadFieldNames($component));
    }

    /** @return list<string> Names of every upload field on the rendered form, in order. */
    private function uploadFieldNames(Testable $component): array
    {
        $names = [];

        foreach ($component->instance()->getSchema('form')->getFlatFields() as $name => $field) {
            if ($field instanceof SpatieMediaLibraryFileUpload) {
                $names[] = $name;
            }
        }

        return $names;
    }

    public function test_the_model_registers_only_the_two_slots_plus_the_readable_legacy_collection(): void
    {
        $category = ServiceCategory::factory()->create();
        $category->registerMediaCollections();

        $registered = collect($category->mediaCollections)->pluck('name')->all();

        $this->assertSame(['image', ServiceCategory::MEDIA_HERO_IMAGE, ServiceCategory::MEDIA_VECTOR], $registered);
        $this->assertFalse(defined(ServiceCategory::class.'::MEDIA_SLIDER_BACKGROUND'));
        $this->assertFalse(defined(ServiceCategory::class.'::MEDIA_SLIDER_FOREGROUND'));
    }

    /**
     * A row already stored in a withdrawn collection (uploaded while the
     * form still offered it) is left exactly where it is: unregistering a
     * collection only stops the form and API from using it, it never
     * deletes media — saving the category must not touch it either.
     */
    public function test_media_left_in_a_withdrawn_slider_collection_is_preserved_and_no_longer_exposed(): void
    {
        $category = ServiceCategory::factory()->create();
        $orphan = $category->addMedia(UploadedFile::fake()->image('old-bg.png'))->toMediaCollection('service_category_slider_background');

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm(['name.en' => 'Renamed', ServiceCategory::MEDIA_VECTOR => [UploadedFile::fake()->image('vector.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('media', ['id' => $orphan->id, 'collection_name' => 'service_category_slider_background']);
        $this->assertSame($orphan->id, $category->fresh()->getFirstMedia('service_category_slider_background')?->id);

        $images = (new ServiceCategoryImagesResource($category->fresh()))->resolve();
        $this->assertSame(['hero_image', 'vector'], array_keys($images));
        $this->assertStringEndsWith('.png', (string) $images['vector']);
        $this->assertStringNotContainsString('old-bg', json_encode($images), 'The orphaned slider media never leaks into the category images.');
    }

    public function test_content_manager_can_upload_every_category_image_slot_to_the_public_disk(): void
    {
        $category = ServiceCategory::factory()->create();

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm([
                ServiceCategory::MEDIA_HERO_IMAGE => [UploadedFile::fake()->image('hero.png')],
                ServiceCategory::MEDIA_VECTOR => [UploadedFile::fake()->image('vector.png')],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();

        // One file per slot, each in its own collection, all on the public disk.
        foreach ($this->categorySlots() as $collection) {
            $this->assertSame(1, $category->getMedia($collection)->count(), $collection);
            $this->assertSame('filament_public', $category->getFirstMedia($collection)->disk, $collection);
        }
        $this->assertFalse($category->hasMedia('image'), 'The form must not write into the legacy collection.');
        $this->assertFalse($category->hasMedia('service_category_card_image'));
        foreach (self::WITHDRAWN_SLIDER_SLOTS as $withdrawn) {
            $this->assertFalse($category->hasMedia($withdrawn), "{$withdrawn} is not a category slot.");
        }
    }

    public function test_editing_a_category_loads_its_existing_slot_media(): void
    {
        $category = ServiceCategory::factory()->create();
        $hero = $category->addMedia(UploadedFile::fake()->image('hero.png'))->toMediaCollection(ServiceCategory::MEDIA_HERO_IMAGE);
        $vector = $category->addMedia(UploadedFile::fake()->image('vector.png'))->toMediaCollection(ServiceCategory::MEDIA_VECTOR);

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->assertOk()
            // singleFile collections hydrate as the media uuid; an empty slot as null.
            ->assertFormSet([
                ServiceCategory::MEDIA_HERO_IMAGE => $hero->uuid,
                ServiceCategory::MEDIA_VECTOR => $vector->uuid,
            ]);
    }

    /**
     * Replacing any one slot must replace only that slot: every other slot
     * and the legacy upload keep the exact media record they had.
     */
    #[DataProvider('categorySlotProvider')]
    public function test_replacing_one_category_slot_leaves_every_other_slot_untouched(string $replaced): void
    {
        $category = ServiceCategory::factory()->create();
        $legacy = $category->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('image');

        $before = [];
        foreach ($this->categorySlots() as $collection) {
            $before[$collection] = $category->addMedia(UploadedFile::fake()->image("old-{$collection}.png"))->toMediaCollection($collection);
        }

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm([$replaced => [UploadedFile::fake()->image('new.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();

        // singleFile: exactly one file in the replaced slot, and not the old one …
        $this->assertSame(1, $category->getMedia($replaced)->count());
        $this->assertNotSame($before[$replaced]->id, $category->getFirstMedia($replaced)->id);
        $this->assertDatabaseMissing('media', ['id' => $before[$replaced]->id]);

        // … while every other slot, legacy included, is untouched.
        foreach ($this->categorySlots() as $collection) {
            if ($collection === $replaced) {
                continue;
            }
            $this->assertSame($before[$collection]->id, $category->getFirstMedia($collection)->id, "{$collection} was touched by replacing {$replaced}");
        }
        $this->assertSame($legacy->id, $category->getFirstMedia('image')->id);
    }

    /** @return array<string, array{string}> */
    public static function categorySlotProvider(): array
    {
        return [
            'hero' => [ServiceCategory::MEDIA_HERO_IMAGE],
            'vector' => [ServiceCategory::MEDIA_VECTOR],
        ];
    }

    public function test_hero_slot_falls_back_to_the_legacy_image_but_no_other_slot_does(): void
    {
        $category = ServiceCategory::factory()->create();
        $legacy = $category->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('image');

        // Existing record: the old upload keeps serving the hero slide — the
        // only place it was ever rendered — and nothing else.
        $this->assertSame($legacy->id, $category->heroImage()->id);
        $this->assertTrue($category->usesLegacyImageForHero());
        $this->assertNull($category->vectorImage(), 'The legacy photo is not a vector.');

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->assertSee(__('admin.cms.category_hero_legacy_image_hint'))
            ->fillForm([ServiceCategory::MEDIA_HERO_IMAGE => [UploadedFile::fake()->image('hero.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $category->refresh();

        // The dedicated hero image now wins; the legacy media is preserved.
        $this->assertSame(ServiceCategory::MEDIA_HERO_IMAGE, $category->heroImage()->collection_name);
        $this->assertFalse($category->usesLegacyImageForHero());
        $this->assertSame($legacy->id, $category->getFirstMedia('image')->id);
    }

    public function test_vector_never_falls_back_to_the_hero_image(): void
    {
        $category = ServiceCategory::factory()->create();
        $category->addMedia(UploadedFile::fake()->image('hero.png'))->toMediaCollection(ServiceCategory::MEDIA_HERO_IMAGE);

        $this->assertNotNull($category->heroImage());
        $this->assertNull($category->vectorImage());
    }

    public function test_category_table_thumbnail_is_the_vector_and_never_the_hero_or_legacy_image(): void
    {
        $withVector = ServiceCategory::factory()->create();
        $withVector->addMedia(UploadedFile::fake()->image('hero.png'))->toMediaCollection(ServiceCategory::MEDIA_HERO_IMAGE);
        $withVector->addMedia(UploadedFile::fake()->image('vector.png'))->toMediaCollection(ServiceCategory::MEDIA_VECTOR);

        $legacyOnly = ServiceCategory::factory()->create();
        $legacyOnly->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('image');

        $vectorUrl = $withVector->getFirstMediaUrl(ServiceCategory::MEDIA_VECTOR);

        // The media disk publishes a host-relative URL (/storage/...), which a
        // plain ImageColumn would misread as a disk path and drop, rendering
        // an empty <img src>. The table must emit the media URL as-is.
        $this->assertStringStartsWith('/storage/', $vectorUrl);

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(ListServiceCategories::class)
            ->assertOk()
            ->loadTable()
            ->assertSeeHtml('src="'.$vectorUrl.'"')
            ->assertDontSeeHtml('src="'.$withVector->getFirstMediaUrl(ServiceCategory::MEDIA_HERO_IMAGE).'"')
            ->assertDontSeeHtml('src="'.$legacyOnly->getFirstMediaUrl('image').'"');
    }

    public function test_content_manager_can_create_a_category_with_a_vector(): void
    {
        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(CreateServiceCategory::class)
            ->fillForm([
                'name.en' => 'Data & Business Intelligence',
                'name.ar' => 'البيانات وذكاء الأعمال',
                'key' => 'data-business-intelligence',
                'status' => 'published',
                'sort_order' => 3,
                ServiceCategory::MEDIA_VECTOR => [UploadedFile::fake()->image('data.svg')],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $category = ServiceCategory::query()->where('key', 'data-business-intelligence')->firstOrFail();

        $this->assertSame('Data & Business Intelligence', $category->getTranslation('name', 'en'));
        $this->assertSame(3, $category->sort_order);
        $this->assertNotNull($category->vectorImage());
        $this->assertNull($category->heroImage());
    }

    public function test_service_form_lets_the_admin_name_assign_publish_and_order_a_service(): void
    {
        $category = ServiceCategory::factory()->create();
        $service = Service::factory()->create(['service_category_id' => $category->id]);

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('title.en')
            ->assertFormFieldExists('title.ar')
            ->assertFormFieldExists('service_category_id')
            ->assertFormFieldExists('status')
            ->assertFormFieldExists('sort_order');
    }

    // ── Services page: the service block's own fields ─────────────────────

    public function test_service_form_exposes_the_services_page_block_fields(): void
    {
        $service = Service::factory()->create();

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('description.en')
            ->assertFormFieldExists('description.ar')
            ->assertFormFieldExists('features.en')
            ->assertFormFieldExists('features.ar')
            ->assertFormFieldExists(Service::MEDIA_VECTOR)
            ->assertFormFieldExists(Service::MEDIA_MAIN_IMAGE)
            ->assertFormFieldDoesNotExist('image')
            ->assertFormFieldExists('cta_link');
    }

    public function test_content_manager_can_upload_both_service_image_slots_to_the_public_disk(): void
    {
        $service = Service::factory()->create();

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->fillForm([
                Service::MEDIA_VECTOR => [UploadedFile::fake()->image('vector.png')],
                Service::MEDIA_MAIN_IMAGE => [UploadedFile::fake()->image('main.png')],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $service->refresh();

        // One file per slot, each in its own collection — pinned to
        // filament_public like the category images, so the upload has a
        // public URL instead of landing on the private default disk.
        foreach ([Service::MEDIA_VECTOR, Service::MEDIA_MAIN_IMAGE] as $collection) {
            $this->assertSame(1, $service->getMedia($collection)->count(), $collection);
            $this->assertSame('filament_public', $service->getFirstMedia($collection)->disk, $collection);
        }
        $this->assertFalse($service->hasMedia('image'), 'The form must not write into the legacy collection.');
    }

    public function test_service_table_renders_the_main_image_and_falls_back_to_the_legacy_image(): void
    {
        $legacyOnly = Service::factory()->create();
        $legacyOnly->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('image');

        $withMain = Service::factory()->create();
        $withMain->addMedia(UploadedFile::fake()->image('old.png'))->toMediaCollection('image');
        $withMain->addMedia(UploadedFile::fake()->image('main.png'))->toMediaCollection(Service::MEDIA_MAIN_IMAGE);

        $legacyUrl = $legacyOnly->getFirstMediaUrl('image');
        $mainUrl = $withMain->getFirstMediaUrl(Service::MEDIA_MAIN_IMAGE);

        $this->assertStringStartsWith('/storage/', $legacyUrl);
        $this->assertStringStartsWith('/storage/', $mainUrl);

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(ListServices::class)
            ->assertOk()
            ->loadTable()
            ->assertSeeHtml('src="'.$legacyUrl.'"')
            ->assertSeeHtml('src="'.$mainUrl.'"')
            ->assertDontSeeHtml('src="'.$withMain->getFirstMediaUrl('image').'"');
    }

    public function test_replacing_the_service_main_image_keeps_the_vector_and_the_legacy_image(): void
    {
        $service = Service::factory()->create();
        $legacy = $service->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('image');
        $vector = $service->addMedia(UploadedFile::fake()->image('vector.png'))->toMediaCollection(Service::MEDIA_VECTOR);
        $oldMain = $service->addMedia(UploadedFile::fake()->image('old-main.png'))->toMediaCollection(Service::MEDIA_MAIN_IMAGE);

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->fillForm([Service::MEDIA_MAIN_IMAGE => [UploadedFile::fake()->image('new-main.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $service->refresh();

        $this->assertSame(1, $service->getMedia(Service::MEDIA_MAIN_IMAGE)->count());
        $this->assertNotSame($oldMain->id, $service->mainImage()->id);
        $this->assertDatabaseMissing('media', ['id' => $oldMain->id]);
        $this->assertSame($vector->id, $service->vectorImage()->id);
        $this->assertSame($legacy->id, $service->getFirstMedia('image')->id);
    }

    public function test_replacing_the_service_vector_keeps_the_main_image(): void
    {
        $service = Service::factory()->create();
        $main = $service->addMedia(UploadedFile::fake()->image('main.png'))->toMediaCollection(Service::MEDIA_MAIN_IMAGE);
        $oldVector = $service->addMedia(UploadedFile::fake()->image('old-vector.png'))->toMediaCollection(Service::MEDIA_VECTOR);

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->fillForm([Service::MEDIA_VECTOR => [UploadedFile::fake()->image('new-vector.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $service->refresh();

        $this->assertSame(1, $service->getMedia(Service::MEDIA_VECTOR)->count());
        $this->assertNotSame($oldVector->id, $service->vectorImage()->id);
        $this->assertDatabaseMissing('media', ['id' => $oldVector->id]);
        $this->assertSame($main->id, $service->mainImage()->id);
    }

    public function test_service_main_slot_falls_back_to_the_legacy_image_but_the_vector_never_does(): void
    {
        $service = Service::factory()->create();
        $legacy = $service->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('image');

        // The old block image was the main photo — never the vector.
        $this->assertSame($legacy->id, $service->mainImage()->id);
        $this->assertTrue($service->usesLegacyImageForMain());
        $this->assertNull($service->vectorImage());

        Livewire::actingAs($this->contentManager(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->assertSee(__('admin.cms.service_main_legacy_image_hint'))
            ->fillForm([Service::MEDIA_MAIN_IMAGE => [UploadedFile::fake()->image('main.png')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $service->refresh();

        $this->assertSame(Service::MEDIA_MAIN_IMAGE, $service->mainImage()->collection_name);
        $this->assertFalse($service->usesLegacyImageForMain());
        $this->assertSame($legacy->id, $service->getFirstMedia('image')->id);
    }
}
