<?php

namespace Tests\Feature;

use App\Filament\Resources\JourneyResource\Pages\CreateJourney;
use App\Models\Journey;
use App\Services\Journeys\JourneyPublication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The restricted-activity policy is an administrator's own decision, never
 * something a journey arrives with.
 *
 * A journey that needs no approved policy must never be held back by one,
 * and the mechanism itself stays available to every journey — it is one
 * optional toggle on the generic form, not a classification of journeys.
 */
class JourneyActivityPolicyDefaultTest extends TestCase
{
    use RecordsJourneyBookings;
    use RefreshDatabase;

    public function test_a_new_journey_carries_no_activity_policy_requirement(): void
    {
        $journey = Journey::factory()->create();

        $this->assertNotTrue($journey->activity_policy['required'] ?? false);
        $this->assertSame([], app(JourneyPublication::class)->commercialBlockers($journey));
    }

    public function test_the_create_form_opens_with_the_policy_switched_off(): void
    {
        $admin = $this->adminWith('content.view', 'content.create', 'journey_pricing.view', 'journey_pricing.update');

        $state = Livewire::actingAs($admin, 'admin')->test(CreateJourney::class)
            ->assertSuccessful()
            ->get('data');

        $this->assertNotTrue($state['activity_policy']['required'] ?? false);
        $this->assertNotTrue($state['activity_policy']['approved'] ?? false);
        $this->assertTrue(blank($state['activity_policy']['item_key'] ?? null));
    }

    public function test_switching_the_policy_on_without_naming_the_activity_is_what_holds_publication(): void
    {
        $journey = Journey::factory()->create();
        $publication = app(JourneyPublication::class);

        // Off: the whole policy branch is inert, whatever else is stored.
        $journey->activity_policy = ['required' => false, 'approved' => false, 'item_key' => null];
        $this->assertSame([], $publication->commercialBlockers($journey));

        // On, with no activity named: the policy's own requirements apply.
        $journey->activity_policy = ['required' => true, 'approved' => false, 'item_key' => null];
        $blockers = $publication->commercialBlockers($journey);
        $this->assertNotEmpty($blockers);
        $this->assertContains(__('journey_setup.activity_item_missing'), $blockers);

        // Nothing here depends on which journey it is.
        $other = Journey::factory()->create(['slug' => 'another-journey-entirely']);
        $other->activity_policy = $journey->activity_policy;
        $this->assertSame($blockers, $publication->commercialBlockers($other));
    }
}
