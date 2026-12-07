<?php

namespace Tests\Feature\Journeys;

use App\Enums\ContentStatus;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Journey;
use App\Services\Journeys\JourneyPublication;
use App\Support\Localization\PublicLocales;
use Database\Seeders\LuxorDayTripFromHurghadaSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Why a journey cannot be published, and that the owner is told.
 *
 * Publication used to be refused in silence. The Publish action threw a
 * validation exception keyed to `data.status`, a select inside the
 * Publication panel on another tab, with the confirmation modal still open
 * over it — so an owner pressed Publish, the dialog sat there, no
 * notification appeared, no field error appeared, and the journey stayed a
 * draft with nothing anywhere saying why.
 *
 * The reasons themselves were no better: raw column names and locale codes
 * (`meta_title (fr)`), forty-four of them on one line for a journey short of
 * its six languages.
 *
 * Nothing here weakens a requirement. The same check still decides, and it
 * still decides last.
 */
class JourneyPublicationReadinessTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    /**
     * A journey with nothing outstanding: the seeded Luxor day trip, which
     * carries all six languages, a cover photograph, its itinerary and a
     * complete policy, with the factory's priced operating costs over it.
     *
     * Seeded rather than assembled field by field, so "ready" means what the
     * application means by it and not what this test remembered to fill in.
     */
    private function publishableJourney(): Journey
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(LuxorDayTripFromHurghadaSeeder::class);

        $journey = Journey::where('slug', 'luxor-day-trip-from-hurghada')->firstOrFail();
        $journey->update(array_intersect_key(
            Journey::factory()->withOperatingCosts()->raw(),
            array_flip(Journey::PRICING_COLUMNS),
        ));
        $this->configureExchangeRate();

        return $journey->fresh();
    }

    /** An admin who may edit a journey and change its publication state. */
    private function publisher()
    {
        return $this->adminWith(
            'content.view', 'content.update', 'content.publish',
            'journey_pricing.view', 'journey_pricing.update',
        );
    }

    /** A journey that is complete except for its French text. */
    private function missingFrench(): Journey
    {
        $journey = $this->publishableJourney();

        foreach (['title', 'short_description', 'overview'] as $field) {
            $journey->setTranslation($field, 'fr', '');
        }

        $journey->status = ContentStatus::Draft;
        $journey->save();

        return $journey->fresh();
    }

    public function test_a_journey_that_is_ready_has_nothing_outstanding(): void
    {
        $this->seedPermissions();

        $this->assertSame([], app(JourneyPublication::class)->readiness($this->publishableJourney()));
    }

    /**
     * A missing language is named as a language, and its fields as the form
     * labels them — never as the columns they are stored in.
     */
    public function test_missing_text_is_grouped_by_language_and_named_in_the_owners_words(): void
    {
        $this->seedPermissions();
        $readiness = app(JourneyPublication::class)->readiness($this->missingFrench());

        $this->assertCount(1, $readiness, 'Only French is short of anything.');

        [$group] = $readiness;

        $this->assertSame(
            __('journey_setup.group_text', ['language' => PublicLocales::nativeName('fr')]),
            $group['heading'],
        );
        $this->assertSame(
            __('journey_setup.where_text', ['language' => PublicLocales::nativeName('fr')]),
            $group['where'],
            'The group says where on the form to go.',
        );
        $this->assertSame(
            [
                __('admin.journeys.field_title'),
                __('admin.journeys.field_short_description'),
                __('admin.journeys.field_overview'),
            ],
            $group['items'],
        );
    }

    public function test_no_blocker_names_a_database_column_or_a_locale_code(): void
    {
        $this->seedPermissions();
        $journey = $this->publishableJourney();
        $journey->forceFill(['destination_id' => null])->save();

        foreach (['title', 'meta_title', 'short_description'] as $field) {
            $journey->setTranslation($field, 'de', '');
        }
        $journey->save();

        $blockers = app(JourneyPublication::class)->blockers($journey->fresh());

        $this->assertNotEmpty($blockers, 'This journey is meant to be short of several things.');

        foreach ($blockers as $blocker) {
            $this->assertStringNotContainsString('_', $blocker, "A blocker reads as a column name: $blocker");
            $this->assertDoesNotMatchRegularExpression('/\((?:en|fr|de|ru|zh|uk|ar)\)/', $blocker, "A blocker names a locale code: $blocker");
        }
    }

    /**
     * The readiness panel is on the screen whichever tab is open, and it is
     * on the screen BEFORE anything is pressed.
     */
    public function test_the_edit_screen_shows_what_is_outstanding_without_being_asked(): void
    {
        $this->seedPermissions();
        $journey = $this->missingFrench();

        Livewire::actingAs($this->publisher(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful()
            ->assertSee(__('journey_setup.readiness'))
            ->assertSee(__('journey_setup.group_text', ['language' => PublicLocales::nativeName('fr')]))
            ->assertSee(__('admin.journeys.field_short_description'))
            ->assertDontSee(__('journey_setup.readiness_ready'));
    }

    public function test_the_edit_screen_says_so_when_a_journey_is_ready(): void
    {
        $this->seedPermissions();
        $journey = $this->publishableJourney();
        $journey->forceFill(['status' => ContentStatus::Draft])->save();

        Livewire::actingAs($this->publisher(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful()
            ->assertSee(__('journey_setup.readiness_ready'));
    }

    /**
     * The refusal itself. The journey stays a draft AND the owner is told,
     * with the reason grouped and placed.
     */
    public function test_a_refused_publish_says_why_and_leaves_the_journey_a_draft(): void
    {
        $this->seedPermissions();
        $journey = $this->missingFrench();

        Livewire::actingAs($this->publisher(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->callAction(TestAction::make('publish'))
            ->assertNotified(__('journey_setup.publication_refused'));

        $this->assertSame(ContentStatus::Draft, $journey->fresh()->status);
    }

    /**
     * The configuration going stale while the form sat open.
     *
     * The page is loaded when the journey is ready, the cover photo is then
     * removed somewhere else, and Publish is pressed. The readiness panel
     * on the screen says ready; the recheck at the moment of the press does
     * not, and it is the one that decides.
     */
    public function test_publication_is_rechecked_when_the_button_is_pressed(): void
    {
        $this->seedPermissions();
        $journey = $this->publishableJourney();
        $journey->forceFill(['status' => ContentStatus::Draft])->save();

        $page = Livewire::actingAs($this->publisher(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSee(__('journey_setup.readiness_ready'));

        $journey->getMedia('cover')->each->delete();

        $page->callAction(TestAction::make('publish'))
            ->assertNotified(__('journey_setup.publication_refused'));

        $this->assertSame(ContentStatus::Draft, $journey->fresh()->status);
    }

    public function test_a_complete_journey_publishes(): void
    {
        $this->seedPermissions();
        $journey = $this->publishableJourney();
        $journey->forceFill(['status' => ContentStatus::Draft, 'published_at' => null])->save();

        Livewire::actingAs($this->publisher(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->callAction(TestAction::make('publish'))
            ->assertNotified(__('admin.cms.action_published'));

        $fresh = $journey->fresh();
        $this->assertSame(ContentStatus::Published, $fresh->status);
        $this->assertNotNull($fresh->published_at);
    }

    /**
     * The other way in: Status set to Published on the form and saved. The
     * save is refused and the status is not persisted.
     */
    public function test_saving_the_status_as_published_is_refused_for_an_incomplete_journey(): void
    {
        $this->seedPermissions();
        $journey = $this->missingFrench();

        Livewire::actingAs($this->publisher(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->set('data.status', ContentStatus::Published->value)
            ->call('save')
            ->assertHasFormErrors(['status']);

        $this->assertSame(ContentStatus::Draft, $journey->fresh()->status);
    }

    /**
     * The preview link goes to the frontend THIS installation runs against.
     *
     * It used to be built from config('seo.public_base_url') — the domain
     * search engines index, which is the production site in every
     * environment on purpose. So a local administrator previewing an
     * unpublished journey sent production a draft slug and a preview token
     * signed with the local APP_KEY, which production cannot decrypt: the
     * preview failed, and the token and slug landed in production's logs.
     */
    public function test_the_preview_link_targets_this_installations_frontend(): void
    {
        $this->seedPermissions();
        config([
            'journeys.preview_base_url' => 'http://localhost:3000',
            'seo.public_base_url' => 'https://thevtravel.example',
        ]);

        $journey = $this->publishableJourney();

        $html = Livewire::actingAs($this->publisher(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->html();

        $this->assertStringContainsString('http://localhost:3000/en/journeys/'.$journey->slug.'?preview_token=', $html);
        $this->assertStringNotContainsString('https://thevtravel.example/en/journeys/', $html);
    }
}
