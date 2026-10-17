<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\ServiceCategoryResource;
use App\Filament\Resources\ServiceCategoryResource\Pages\EditServiceCategory;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Models\Admin;
use App\Models\Service;
use App\Models\ServiceCategory;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Pins that the ACTUAL Filament image upload fields on the ServiceCategory
 * and Service forms accept GIF — not just that config/media.php lists it.
 *
 * Three layers are checked, because each is where an upload can be turned
 * away: the field's own getAcceptedFileTypes() (the server-side `mimetypes:`
 * rule Filament derives from it), the FilePond acceptedFileTypes list the
 * rendered page embeds for the browser's client-side check, and a real
 * animated GIF pushed through the live EditServiceCategory component —
 * temporary upload, validation, save into the media collection.
 */
class ServiceCategoryGifUploadTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml', 'image/gif'];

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

        $this->seed(RolesPermissionsSeeder::class);

        Storage::fake('public');
        Storage::fake('filament_public');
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

    /**
     * Livewire's testing upload path needs a Testing\File; once it lands as a
     * TemporaryUploadedFile the `mimetypes:` rule sniffs the STORED bytes, so
     * a real GIF payload is what gets validated, not the file name.
     */
    private function animatedGif(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, hex2bin(self::ANIMATED_GIF_HEX));
    }

    // ─── Layer 1: the field objects ──────────────────────────────────────────

    public function test_every_service_category_image_field_accepts_exactly_the_shared_image_types_including_gif(): void
    {
        $category = ServiceCategory::factory()->create();

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->assertOk();

        $slots = [
            ServiceCategory::MEDIA_HERO_IMAGE,
            ServiceCategory::MEDIA_VECTOR,
        ];

        foreach ($slots as $slot) {
            $component->assertFormFieldExists($slot, 'form', function (SpatieMediaLibraryFileUpload $field) use ($slot): bool {
                $this->assertSame(self::EXPECTED_IMAGE_TYPES, $field->getAcceptedFileTypes(), "Runtime accepted types of {$slot}.");
                $this->assertSame($slot, $field->getCollection());

                return true;
            });
        }
    }

    public function test_every_service_image_field_accepts_exactly_the_shared_image_types_including_gif(): void
    {
        $service = Service::factory()->create();

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->assertOk();

        foreach ([Service::MEDIA_VECTOR, Service::MEDIA_MAIN_IMAGE] as $slot) {
            $component->assertFormFieldExists($slot, 'form', function (SpatieMediaLibraryFileUpload $field) use ($slot): bool {
                $this->assertSame(self::EXPECTED_IMAGE_TYPES, $field->getAcceptedFileTypes(), "Runtime accepted types of {$slot}.");

                return true;
            });
        }
    }

    // ─── Layer 2: what the browser is told ───────────────────────────────────

    /**
     * FilePond validates the type client-side from the acceptedFileTypes
     * list the page embeds at render time — the list a browser keeps until
     * the page is reloaded. The rendered edit page must already carry GIF.
     */
    public function test_the_rendered_edit_page_embeds_gif_in_every_filepond_accepted_types_list(): void
    {
        $category = ServiceCategory::factory()->create();

        $html = $this->actingAs($this->superAdmin(), 'admin')
            ->get(ServiceCategoryResource::getUrl('edit', ['record' => $category]))
            ->assertOk()
            ->getContent();

        preg_match_all("/acceptedFileTypes:\s*JSON\.parse\('([^']*)'\)/u", $html, $matches);

        $this->assertCount(2, $matches[1], 'Two image slots (hero, vector) are rendered on the ServiceCategory form.');

        foreach ($matches[1] as $raw) {
            $embedded = json_decode(stripslashes(json_decode('"'.$raw.'"')), true);

            $this->assertSame(self::EXPECTED_IMAGE_TYPES, $embedded);
        }
    }

    // ─── Layer 3: a real GIF through the live component ──────────────────────

    public function test_a_real_gif_uploads_through_the_hero_image_field_and_is_stored(): void
    {
        $category = ServiceCategory::factory()->create();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm([ServiceCategory::MEDIA_HERO_IMAGE => [$this->animatedGif('hero.gif')]])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertHasNoErrors();

        $media = $category->fresh()->heroImage();

        $this->assertNotNull($media, 'The GIF was rejected by the hero image field.');
        $this->assertSame('image/gif', $media->mime_type);
        $this->assertSame(ServiceCategory::MEDIA_HERO_IMAGE, $media->collection_name);
        $this->assertSame('filament_public', $media->disk);
        $this->assertStringEndsWith('.gif', $media->file_name);
        $this->assertSame(
            hex2bin(self::ANIMATED_GIF_HEX),
            Storage::disk('filament_public')->get($media->getPathRelativeToRoot()),
            'The animated GIF must be stored byte-for-byte, not flattened.',
        );
    }

    public function test_a_real_gif_uploads_through_the_vector_field_and_is_stored(): void
    {
        $category = ServiceCategory::factory()->create();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
            ->fillForm([ServiceCategory::MEDIA_VECTOR => [$this->animatedGif('vector.gif')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $media = $category->fresh()->vectorImage();

        $this->assertNotNull($media, 'The GIF was rejected by the vector field.');
        $this->assertSame('image/gif', $media->mime_type);
        $this->assertNull($category->fresh()->getFirstMedia(ServiceCategory::MEDIA_HERO_IMAGE), 'Only the vector slot was touched.');
    }

    public function test_a_real_gif_uploads_through_the_service_main_image_field(): void
    {
        $service = Service::factory()->create();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->fillForm([Service::MEDIA_MAIN_IMAGE => [$this->animatedGif('main.gif')]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('image/gif', $service->fresh()->mainImage()?->mime_type);
    }

    /**
     * Non-images still fail the field's `mimetypes:` rule — and the message
     * that rule produces is the one an admin sees in the browser, so it must
     * list GIF. (A text file merely RENAMED `.gif` is a known gap: Flysystem
     * treats `text/plain` as inconclusive and falls back to the extension,
     * and did so for `.png`/`.jpg` before GIF was added — unchanged here.)
     */
    public function test_the_hero_image_field_still_rejects_non_images_and_its_message_lists_gif(): void
    {
        foreach (['notes.txt' => 'plain text', 'doc.pdf' => "%PDF-1.4\n%%EOF"] as $name => $content) {
            $category = ServiceCategory::factory()->create();

            $component = Livewire::actingAs($this->superAdmin(), 'admin')
                ->test(EditServiceCategory::class, ['record' => $category->getRouteKey()])
                ->fillForm([ServiceCategory::MEDIA_HERO_IMAGE => [UploadedFile::fake()->createWithContent($name, $content)]])
                ->call('save')
                ->assertHasFormErrors([ServiceCategory::MEDIA_HERO_IMAGE]);

            $message = $component->errors()->first('data.'.ServiceCategory::MEDIA_HERO_IMAGE);

            $this->assertStringContainsString('image/gif', $message, "The rejection for {$name} must advertise GIF as accepted.");
            $this->assertNull($category->fresh()->getFirstMedia(ServiceCategory::MEDIA_HERO_IMAGE), "{$name} must not be stored.");
        }
    }
}
