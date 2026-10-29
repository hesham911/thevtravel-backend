<?php

namespace Tests\Feature\Media;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\DestinationResource\Pages\ListDestinations;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Filament\Resources\JourneyResource\Pages\ListJourneys;
use App\Filament\Resources\TestimonialResource\Pages\ListTestimonials;
use App\Models\Admin;
use App\Models\Destination;
use App\Models\Journey;
use App\Models\Testimonial;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * A list's thumbnail has to show the picture belonging to THAT row, from the
 * collection the column is named for, and a neutral mark when the row has no
 * picture at all — never a blank box and never a neighbour's image.
 *
 * The defect these pin was in the data, not in the column configuration.
 * Filament addresses media by `media.uuid`, and rows written around Eloquent
 * — a SQL import, a dump from another environment — arrive without one.
 * ImageColumn only resolves a URL for a state item that is `filled()`, so a
 * null uuid rendered `<img src="">`; the matching form upload showed an empty
 * dropzone for a record that had a file; and saving that form would have
 * DELETED the file, because deleteAbandonedFiles() keeps only the uuids the
 * form posted back. See the backfill_missing_media_uuids migration.
 */
class TableThumbnailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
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

    /** Recreates a row imported around Eloquent, which never got a uuid. */
    private function stripUuid(Media $media): void
    {
        DB::table('media')->where('id', $media->id)->update(['uuid' => null]);
    }

    /** Runs the backfill the way an upgrade would, against the test database. */
    private function runBackfill(): void
    {
        (require base_path('database/migrations/2026_10_29_060805_backfill_missing_media_uuids.php'))->up();
    }

    // ─── The data defect the migration repairs ───────────────────────────────

    public function test_a_media_row_imported_without_a_uuid_is_given_one(): void
    {
        $journey = Journey::factory()->create();
        $media = $journey->addMedia(UploadedFile::fake()->image('cover.jpg'))->toMediaCollection('cover');

        $this->stripUuid($media);
        $this->assertNull($media->fresh()->uuid);

        $this->runBackfill();

        $this->assertNotNull($media->fresh()->uuid);
    }

    public function test_the_backfill_leaves_an_existing_uuid_alone_and_is_repeatable(): void
    {
        $journey = Journey::factory()->create();
        $media = $journey->addMedia(UploadedFile::fake()->image('cover.jpg'))->toMediaCollection('cover');
        $original = $media->uuid;

        $this->runBackfill();
        $this->runBackfill();

        $this->assertSame($original, $media->fresh()->uuid);
    }

    public function test_every_backfilled_row_gets_a_uuid_of_its_own(): void
    {
        foreach (range(1, 3) as $i) {
            $journey = Journey::factory()->create();
            $this->stripUuid(
                $journey->addMedia(UploadedFile::fake()->image("cover-{$i}.jpg"))->toMediaCollection('cover')
            );
        }

        $this->runBackfill();

        $uuids = Media::query()->pluck('uuid');

        $this->assertCount(3, $uuids);
        $this->assertCount(3, $uuids->unique(), 'Two media rows ended up sharing a uuid.');
        $this->assertTrue($uuids->every(fn (?string $uuid): bool => filled($uuid)));
    }

    // ─── Each row draws its own file ─────────────────────────────────────────

    public function test_each_journey_row_shows_its_own_cover(): void
    {
        $first = Journey::factory()->create();
        $second = Journey::factory()->create();

        $first->addMedia(UploadedFile::fake()->image('first-cover.jpg'))->toMediaCollection('cover');
        $second->addMedia(UploadedFile::fake()->image('second-cover.jpg'))->toMediaCollection('cover');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListJourneys::class)
            ->assertOk()
            ->assertSee('first-cover.jpg')
            ->assertSee('second-cover.jpg');
    }

    /**
     * The reported symptom, reproduced: a row whose media has no uuid renders
     * an empty `src`. After the backfill the same row draws its file.
     */
    public function test_a_row_whose_media_lost_its_uuid_renders_nothing_until_the_backfill(): void
    {
        $journey = Journey::factory()->create();
        $media = $journey->addMedia(UploadedFile::fake()->image('orphaned.jpg'))->toMediaCollection('cover');

        $this->stripUuid($media);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListJourneys::class)
            ->assertOk()
            ->assertDontSee('orphaned.jpg');

        $this->runBackfill();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListJourneys::class)
            ->assertOk()
            ->assertSee('orphaned.jpg');
    }

    /**
     * A Journey carries a `cover` AND an `itinerary_poster`. The column is
     * named for one of them and must never reach for the other.
     */
    public function test_a_record_with_several_collections_shows_only_the_named_one(): void
    {
        $journey = Journey::factory()->create();
        $journey->addMedia(UploadedFile::fake()->image('the-poster.jpg'))->toMediaCollection('itinerary_poster');
        $journey->addMedia(UploadedFile::fake()->image('the-cover.jpg'))->toMediaCollection('cover');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListJourneys::class)
            ->assertOk()
            ->assertSee('the-cover.jpg')
            ->assertDontSee('the-poster.jpg');
    }

    public function test_a_row_without_a_picture_shows_the_neutral_placeholder(): void
    {
        $withImage = Destination::factory()->create();
        $withImage->addMedia(UploadedFile::fake()->image('has-photo.jpg'))->toMediaCollection('image');

        Destination::factory()->create();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListDestinations::class)
            ->assertOk()
            ->assertSee('has-photo.jpg')
            // The empty row gets the inline placeholder, not the other row's
            // photograph and not a blank `src`.
            ->assertSee('data:image/svg+xml;base64,', escape: false);
    }

    public function test_replacing_one_rows_image_leaves_its_neighbour_alone(): void
    {
        $first = Destination::factory()->create();
        $second = Destination::factory()->create();

        $first->addMedia(UploadedFile::fake()->image('outgoing.jpg'))->toMediaCollection('image');
        $second->addMedia(UploadedFile::fake()->image('untouched.jpg'))->toMediaCollection('image');

        // A single-file collection: the new upload replaces the old one.
        $first->addMedia(UploadedFile::fake()->image('incoming.jpg'))->toMediaCollection('image');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListDestinations::class)
            ->assertOk()
            ->assertSee('incoming.jpg')
            ->assertSee('untouched.jpg')
            ->assertDontSee('outgoing.jpg');
    }

    public function test_removing_an_image_returns_that_row_to_the_placeholder(): void
    {
        $destination = Destination::factory()->create();
        $destination->addMedia(UploadedFile::fake()->image('going-away.jpg'))->toMediaCollection('image');

        $destination->clearMediaCollection('image');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListDestinations::class)
            ->assertOk()
            ->assertDontSee('going-away.jpg')
            ->assertSee('data:image/svg+xml;base64,', escape: false);
    }

    public function test_a_testimonial_row_shows_its_own_avatar(): void
    {
        $testimonial = Testimonial::factory()->create();
        $testimonial->addMedia(UploadedFile::fake()->image('their-avatar.jpg'))->toMediaCollection('avatar');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ListTestimonials::class)
            ->assertOk()
            ->assertSee('their-avatar.jpg');
    }

    // ─── The form the table has to agree with ────────────────────────────────

    /**
     * The table and the record's own edit form must show the same file — the
     * comparison that exposed the defect in the first place. Both read the
     * record's `cover` collection, so a uuid is all they needed.
     */
    public function test_the_edit_form_prefills_the_same_file_the_table_shows(): void
    {
        $journey = Journey::factory()->create();
        $media = $journey->addMedia(UploadedFile::fake()->image('agreed.jpg'))->toMediaCollection('cover');

        $this->stripUuid($media);
        $this->runBackfill();

        $uuid = $media->fresh()->uuid;

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->assertOk()
            ->assertFormSet(fn (array $state): bool => array_key_exists($uuid, (array) ($state['cover'] ?? [])));
    }
}
