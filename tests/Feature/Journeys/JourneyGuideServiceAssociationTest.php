<?php

namespace Tests\Feature\Journeys;

use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Journey;
use App\Services\Journeys\JourneyExtras;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Associating an expense row with the tour guide's service, on the form.
 *
 * An expense row's key is its identity — bookings, departure costing and the
 * publication checks all name a cost by it — and it used to be assigned only
 * when the journey was SAVED. Both selects that point at a row (the guide's
 * service, and the activity the policy restricts) offer rows by their key
 * and skip a row that has none, so a cost the owner had just typed could not
 * be associated with anything: they had to save, wait for the form to
 * reload, find the row again and come back. Assigned on Add, the row is
 * usable the moment it appears.
 *
 * The association itself also moved. It was the last field of the collapsed
 * "Availability, weather and cancellation policies" section, two screens
 * away from the costs it names and under a heading about weather. It now
 * sits under the expense table, where the thing it points at is.
 */
class JourneyGuideServiceAssociationTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private function pricingAdmin()
    {
        return $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');
    }

    private function journey(): Journey
    {
        $this->configureExchangeRate();

        return Journey::factory()->withOperatingCosts()->create(['guide_service_item_key' => null]);
    }

    /** A new expense row carries an identity before anything is saved. */
    public function test_a_row_added_to_the_table_has_an_identity_at_once(): void
    {
        $this->seedPermissions();
        $journey = $this->journey();

        $form = Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful();

        $before = array_keys($form->get('data')['expense_editor']);
        $form->callAction(TestAction::make('add')->schemaComponent('expense_editor'));

        $rows = $form->get('data')['expense_editor'];
        $added = array_values(array_diff(array_keys($rows), $before));

        $this->assertCount(1, $added);
        $this->assertMatchesRegularExpression(
            '/^item_[a-z0-9]{12}$/',
            $rows[$added[0]]['key'] ?? '',
            'The row is given an opaque identity on Add, not on save.',
        );
    }

    /**
     * And the guide-service select can name it straight away — which is the
     * whole point of assigning the key early.
     */
    public function test_a_newly_added_row_can_be_named_as_the_guide_service_before_saving(): void
    {
        $this->seedPermissions();
        $journey = $this->journey();

        $form = Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful();

        $before = array_keys($form->get('data')['expense_editor']);
        $form->callAction(TestAction::make('add')->schemaComponent('expense_editor'));

        $rows = $form->get('data')['expense_editor'];
        $uuid = array_values(array_diff(array_keys($rows), $before))[0];
        $key = $rows[$uuid]['key'];

        $form->set("data.expense_editor.$uuid.label.en", 'Licensed guide')
            ->set("data.expense_editor.$uuid.cost_egp", '3000.00')
            ->set("data.expense_editor.$uuid.basis", 'per_departure')
            ->set("data.expense_editor.$uuid.kind", JourneyExtras::MANDATORY)
            ->set('data.guide_service_item_key', $key)
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $journey->fresh();

        $this->assertSame($key, $fresh->guide_service_item_key);
        $this->assertTrue(app(JourneyExtras::class)->hasGuideService($fresh));
        $this->assertFalse(app(JourneyExtras::class)->isGuideServiceOptional($fresh));
    }

    /** An optional row makes the guide something the customer chooses. */
    public function test_an_optional_row_makes_the_guide_a_customer_choice(): void
    {
        $this->seedPermissions();
        $journey = $this->journey();

        $form = Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful();

        $before = array_keys($form->get('data')['expense_editor']);
        $form->callAction(TestAction::make('add')->schemaComponent('expense_editor'));

        $rows = $form->get('data')['expense_editor'];
        $uuid = array_values(array_diff(array_keys($rows), $before))[0];
        $key = $rows[$uuid]['key'];

        $form->set("data.expense_editor.$uuid.label.en", 'Private guide')
            ->set("data.expense_editor.$uuid.cost_egp", '2500.00')
            ->set("data.expense_editor.$uuid.basis", 'per_booking')
            ->set("data.expense_editor.$uuid.kind", JourneyExtras::OPTIONAL)
            ->set("data.expense_editor.$uuid.selling_price_usd", '60.00')
            ->set('data.guide_service_item_key', $key)
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $journey->fresh();

        $this->assertSame($key, $fresh->guide_service_item_key);
        $this->assertTrue(app(JourneyExtras::class)->isGuideServiceOptional($fresh));
    }

    /**
     * "No guide" is a choice the owner can make, not an unlabelled blank,
     * and it is stored as one spelling of absence.
     */
    public function test_a_journey_can_be_declared_to_run_without_a_guide(): void
    {
        $this->seedPermissions();
        $journey = $this->journey();
        $journey->forceFill(['guide_service_item_key' => 'item_guide'])->save();

        Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSee(__('journey_setup.guide_none'))
            ->set('data.guide_service_item_key', '')
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $journey->fresh();

        $this->assertNull($fresh->guide_service_item_key, 'Absence is stored one way, as null.');
        $this->assertFalse(app(JourneyExtras::class)->hasGuideService($fresh));
    }

    /**
     * The field is under the expense table, not in the policies section —
     * and the policies section no longer carries it.
     */
    public function test_the_association_sits_with_the_operating_expenses(): void
    {
        $this->seedPermissions();
        $journey = $this->journey();

        $page = Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->assertSuccessful();

        $html = $page->html();

        $this->assertStringContainsString(__('journey_setup.guide_service_item'), $html);

        $costs = strpos($html, (string) __('journey_setup.operating_items'));
        $guide = strpos($html, (string) __('journey_setup.guide_service_item'));
        $policies = strpos($html, (string) __('journey_setup.policies'));

        $this->assertNotFalse($costs);
        $this->assertNotFalse($guide);
        $this->assertNotFalse($policies);
        $this->assertGreaterThan($costs, $guide, 'The guide association is below the expense table.');
        $this->assertLessThan($policies, $guide, 'And above the policies section, not inside it.');
    }

    /** An existing association survives a save that does not touch it. */
    public function test_a_stored_association_is_not_lost_by_an_ordinary_save(): void
    {
        $this->seedPermissions();
        $journey = $this->journey();
        $journey->forceFill(['guide_service_item_key' => 'item_guide'])->save();

        Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('item_guide', $journey->fresh()->guide_service_item_key);
    }

    /** The option names the row in the owner's words and says which kind it is. */
    public function test_an_option_names_the_expense_and_whether_it_is_included(): void
    {
        $this->seedPermissions();
        $journey = $this->journey();

        $html = Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->id])
            ->html();

        $guideRow = collect($journey->operating_cost_items)->firstWhere('key', 'item_guide');

        $this->assertStringContainsString(
            $guideRow['label']['en'].' — '.__('journey_setup.kind_mandatory'),
            $html,
        );
    }
}
