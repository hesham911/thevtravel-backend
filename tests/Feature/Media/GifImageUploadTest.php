<?php

namespace Tests\Feature\Media;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\TestimonialResource\Pages\CreateTestimonial;
use App\Models\Admin;
use App\Models\Testimonial;
use App\Services\Media\MediaUploadService;
use App\Support\Content\Enums\ContentInputType;
use App\Support\Content\Validation\ContentInputValidationMapper;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * GIF joins the centralized image whitelist in config/media.php. Every image
 * upload field (Filament resources, AdminInputs, ContentInputFactory) and the
 * ContentInputValidationMapper read that one list, so this pins:
 *
 *  - image/gif is accepted, the previously accepted formats still are, and a
 *    non-image is still rejected;
 *  - a GIF stored through MediaUploadService lands on the same disk and
 *    collection as every other image, and its public URL still ends in .gif;
 *  - no conversion is registered, so an ANIMATED GIF is stored byte-for-byte
 *    and never flattened into a static frame.
 */
class GifImageUploadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A 1x1, 2-frame looping GIF89a — the smallest real animation: NETSCAPE
     * loop extension, then two graphic-control + image-descriptor blocks.
     */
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
     * A REAL UploadedFile whose MIME type is sniffed from its bytes, exactly as
     * a browser upload is at runtime. UploadedFile::fake()->createWithContent()
     * is deliberately avoided for validation cases: the testing File derives
     * its MIME type from the file NAME, so a text file named `.gif` would pass.
     */
    private function realUpload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'gif-upload-test-');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** A real, GD-generated raster image of the given extension (jpg/png/webp). */
    private function realRasterImage(string $name): UploadedFile
    {
        // Held in a local: the fake's tmpfile is released with the object.
        $fake = UploadedFile::fake()->image($name);

        return $this->realUpload($name, (string) file_get_contents($fake->getRealPath()));
    }

    private function animatedGif(string $name = 'animated.gif'): UploadedFile
    {
        return $this->realUpload($name, hex2bin(self::ANIMATED_GIF_HEX));
    }

    /**
     * The server-side rule every image upload field registers: Filament's
     * acceptedFileTypes() turns the shared list into `mimetypes:` (see
     * BaseFileUpload::acceptedFileTypes), which validates the sniffed MIME type.
     *
     * @return array<string, bool> validation outcome per file, keyed by file name
     */
    private function validateAgainstSharedWhitelist(UploadedFile ...$files): array
    {
        $rules = ['file', 'mimetypes:'.implode(',', config('media.image_mime_types'))];

        $results = [];

        foreach ($files as $file) {
            $results[$file->getClientOriginalName()] = Validator::make(['image' => $file], ['image' => $rules])->passes();
        }

        return $results;
    }

    // ─── The whitelist ────────────────────────────────────────────────────────

    public function test_the_shared_image_whitelist_gains_gif_and_keeps_every_existing_format(): void
    {
        $this->assertSame(
            ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml', 'image/gif'],
            config('media.image_mime_types'),
        );
    }

    public function test_gif_and_every_previously_supported_image_format_pass_the_shared_whitelist(): void
    {
        $results = $this->validateAgainstSharedWhitelist(
            $this->animatedGif(),
            $this->realRasterImage('photo.jpg'),
            $this->realRasterImage('photo.png'),
            $this->realRasterImage('photo.webp'),
            $this->realUpload('icon.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>'),
        );

        $this->assertSame([
            'animated.gif' => true,
            'photo.jpg' => true,
            'photo.png' => true,
            'photo.webp' => true,
            'icon.svg' => true,
        ], $results);
    }

    public function test_non_image_files_are_still_rejected_by_the_shared_whitelist(): void
    {
        $results = $this->validateAgainstSharedWhitelist(
            $this->realUpload('document.pdf', '%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF'),
            $this->realUpload('notes.txt', 'plain text'),
            // The extension lies but the bytes are text: content sniffing must win.
            $this->realUpload('fake.gif', 'not really a gif'),
            $this->realUpload('script.html', '<html><script>alert(1)</script></html>'),
        );

        $this->assertSame([
            'document.pdf' => false,
            'notes.txt' => false,
            'fake.gif' => false,
            'script.html' => false,
        ], $results);
    }

    /**
     * The content-input path (page section fields) reads the same list through
     * ContentInputValidationMapper, combined with Laravel's `image` rule.
     */
    public function test_the_content_input_image_rules_accept_gif_and_still_reject_non_images(): void
    {
        $rules = (new ContentInputValidationMapper)->rulesFor(ContentInputType::Image);

        $this->assertTrue(Validator::make(['image' => $this->animatedGif()], ['image' => $rules])->passes());
        $this->assertTrue(Validator::make(['image' => $this->realRasterImage('photo.png')], ['image' => $rules])->passes());
        $this->assertFalse(Validator::make(['image' => $this->realUpload('fake.gif', 'not really a gif')], ['image' => $rules])->passes());
    }

    // ─── Filament fields consume the same list ───────────────────────────────

    public function test_resource_image_fields_accept_gif(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(CreateTestimonial::class)
            ->assertFormFieldExists('avatar', 'form', function (SpatieMediaLibraryFileUpload $field): bool {
                $this->assertContains('image/gif', $field->getAcceptedFileTypes(), 'The avatar slot does not accept GIF.');

                return true;
            });
    }

    // ─── Storage and the served file ─────────────────────────────────────────

    public function test_a_gif_is_stored_on_the_same_disk_and_collection_as_other_images(): void
    {
        $testimonial = Testimonial::factory()->create();

        $media = app(MediaUploadService::class)->upload($testimonial, $this->animatedGif(), 'avatar');

        $this->assertSame('filament_public', $media->disk);
        $this->assertSame('avatar', $media->collection_name);
        $this->assertSame('image/gif', $media->mime_type);
        $this->assertSame('animated.gif', $media->file_name);
        Storage::disk('filament_public')->assertExists($media->getPathRelativeToRoot());

        $this->assertSame($media->getKey(), $testimonial->fresh()->getFirstMedia('avatar')?->getKey());
    }

    public function test_the_public_media_url_for_a_gif_points_at_the_gif_itself(): void
    {
        $testimonial = Testimonial::factory()->create();

        app(MediaUploadService::class)->upload($testimonial, $this->animatedGif('avatar.gif'), 'avatar');

        $url = app(MediaUploadService::class)->getUrl($testimonial, 'avatar');

        $this->assertIsString($url);
        $this->assertStringEndsWith('/avatar.gif', $url);
        $this->assertSame('image/gif', $testimonial->fresh()->getFirstMedia('avatar')?->mime_type);
    }

    /**
     * No media conversion is registered on any model, and the frontend URL is
     * always the ORIGINAL file (getFullUrl() with no conversion name). The
     * stored bytes must therefore be identical to the upload — every frame
     * intact — rather than a GD-flattened first frame.
     */
    public function test_an_animated_gif_is_stored_byte_for_byte_and_never_flattened(): void
    {
        $testimonial = Testimonial::factory()->create();
        $original = hex2bin(self::ANIMATED_GIF_HEX);

        $media = app(MediaUploadService::class)->upload($testimonial, $this->animatedGif(), 'avatar');

        $stored = Storage::disk('filament_public')->get($media->getPathRelativeToRoot());

        $this->assertSame($original, $stored);
        $this->assertSame(2, substr_count($stored, "\x21\xF9\x04"), 'Both animation frames survived.');
        $this->assertStringContainsString('NETSCAPE2.0', $stored, 'The loop extension survived.');
        $this->assertSame([], $media->getGeneratedConversions()->all(), 'No conversion was generated for the GIF.');
    }

    public function test_existing_image_uploads_are_unaffected(): void
    {
        $testimonial = Testimonial::factory()->create();

        $media = app(MediaUploadService::class)->upload($testimonial, UploadedFile::fake()->image('main.png'), 'avatar');

        $this->assertSame('filament_public', $media->disk);
        $this->assertSame('image/png', $media->mime_type);
        $this->assertStringEndsWith('/main.png', app(MediaUploadService::class)->getUrl($testimonial, 'avatar'));
    }
}
