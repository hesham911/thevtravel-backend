<?php

namespace Tests\Feature\Journeys;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Resources\JourneyResource\Pages\CreateJourney;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Admin;
use App\Models\Journey;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Naming a journey, and the address that follows from the name.
 *
 * The form used to open on a required field called "Slug" that wanted
 * `luxor-day-trip-from-hurghada` typed by hand, while the journey's actual
 * name was four fieldsets down inside a language tab. An owner creating a
 * journey was asked for its URL before its title.
 *
 * Two rules are pinned here, and they pull in opposite directions on
 * purpose. While a journey is being created the slug follows the title, so
 * nobody types an address. Once it exists the slug is frozen against the
 * title, because an address is a promise to every link that already points
 * at it — and this batch introduces no redirect policy that could keep such
 * a promise if the slug moved.
 */
class JourneyIdentityAndSlugTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
    }

    private function admin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    /** The title is the first thing asked for, and the slug follows it. */
    public function test_the_slug_is_generated_from_the_title_while_creating(): void
    {
        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm(['title.en' => 'Luxor Day Trip from Hurghada'])
            ->assertFormSet(['slug' => 'luxor-day-trip-from-hurghada']);
    }

    /** Correcting the name before saving corrects the address with it. */
    public function test_retyping_the_title_before_saving_regenerates_the_slug(): void
    {
        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm(['title.en' => 'Luxor at Dawn'])
            ->assertFormSet(['slug' => 'luxor-at-dawn'])
            ->fillForm(['title.en' => 'Luxor at Sunset'])
            ->assertFormSet(['slug' => 'luxor-at-sunset']);
    }

    /**
     * An address the administrator typed is theirs. From that point the
     * title no longer drives it, even on a journey not yet saved.
     */
    public function test_an_administrator_who_edits_the_slug_keeps_it(): void
    {
        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm(['title.en' => 'Luxor at Dawn'])
            ->assertFormSet(['slug' => 'luxor-at-dawn'])
            ->fillForm(['slug' => 'luxor-sunrise-special'])
            ->fillForm(['title.en' => 'Luxor at Sunset'])
            ->assertFormSet(['slug' => 'luxor-sunrise-special']);
    }

    /**
     * A title whose address is taken gets a free one rather than a
     * validation error on a field nobody typed into.
     */
    public function test_a_taken_slug_is_suffixed_rather_than_refused(): void
    {
        Journey::factory()->create(['slug' => 'luxor-at-dawn']);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm(['title.en' => 'Luxor at Dawn'])
            ->assertFormSet(['slug' => 'luxor-at-dawn-2']);
    }

    /** A title with nothing sluggable in it leaves the field alone. */
    public function test_a_title_with_no_sluggable_characters_sets_no_slug(): void
    {
        Livewire::actingAs($this->admin(), 'admin')
            ->test(CreateJourney::class)
            ->fillForm(['title.en' => '《》'])
            ->assertFormSet(['slug' => null]);
    }

    /**
     * THE rule of this section: renaming a published journey does not move
     * its address.
     */
    public function test_renaming_a_published_journey_does_not_regenerate_its_slug(): void
    {
        $journey = Journey::factory()->create([
            'slug' => 'luxor-day-trip-from-hurghada',
            'status' => ContentStatus::Published,
            'published_at' => now(),
            'title' => ['en' => 'Luxor Day Trip from Hurghada'],
        ]);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->fillForm(['title.en' => 'Luxor and Karnak in One Day'])
            ->assertFormSet(['slug' => 'luxor-day-trip-from-hurghada']);

        $this->assertSame('luxor-day-trip-from-hurghada', $journey->fresh()->slug);
    }

    /** A draft journey that already exists is just as protected. */
    public function test_renaming_an_existing_draft_does_not_regenerate_its_slug(): void
    {
        $journey = Journey::factory()->create([
            'slug' => 'nile-felucca-afternoon',
            'status' => ContentStatus::Draft,
            'title' => ['en' => 'Nile Felucca Afternoon'],
        ]);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->fillForm(['title.en' => 'Nile Felucca at Sunset'])
            ->assertFormSet(['slug' => 'nile-felucca-afternoon']);
    }

    /**
     * The slug stays editable, and editing it still saves — "where
     * legitimately required" has to remain possible.
     */
    public function test_the_slug_can_still_be_changed_by_hand_on_an_existing_journey(): void
    {
        $journey = Journey::factory()->create(['slug' => 'old-address']);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->fillForm(['slug' => 'new-address'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('new-address', $journey->fresh()->slug);
    }

    /** Unique-slug validation is untouched by the generation. */
    public function test_a_slug_that_collides_is_still_refused_on_save(): void
    {
        Journey::factory()->create(['slug' => 'taken-address']);
        $journey = Journey::factory()->create(['slug' => 'my-address']);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->fillForm(['slug' => 'taken-address'])
            ->call('save')
            ->assertHasFormErrors(['slug']);

        $this->assertSame('my-address', $journey->fresh()->slug);
    }

    /**
     * One input per language for the title, and the English one is the
     * identity panel's. Two fields over one value disagree the moment
     * somebody types into whichever they found first.
     */
    public function test_the_english_title_has_exactly_one_input(): void
    {
        $journey = Journey::factory()->create(['title' => ['en' => 'Luxor at Dawn']]);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->assertFormFieldExists('title.en')
            ->assertFormFieldDoesNotExist('journey_locales_en.title.en')
            ->assertFormFieldExists('journey_locales_fr.title.fr')
            ->assertFormSet(['title.en' => 'Luxor at Dawn']);
    }

    /** And saving from that one input still writes the translation. */
    public function test_the_identity_panel_saves_the_english_title(): void
    {
        $journey = Journey::factory()->create([
            'title' => ['en' => 'Luxor at Dawn', 'fr' => 'Louxor à l’aube'],
        ]);

        Livewire::actingAs($this->admin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->fillForm(['title.en' => 'Luxor and Karnak'])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $journey->fresh();

        $this->assertSame('Luxor and Karnak', $fresh->getTranslation('title', 'en'));
        $this->assertSame('Louxor à l’aube', $fresh->getTranslation('title', 'fr'), 'The other languages are untouched.');
    }
}
