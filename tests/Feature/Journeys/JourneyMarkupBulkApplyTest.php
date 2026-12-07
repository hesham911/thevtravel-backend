<?php

namespace Tests\Feature\Journeys;

use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Admin;
use App\Models\Journey;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * One markup for twelve party sizes, without typing it twelve times.
 *
 * The audit counted the keystrokes: a journey's markup is usually the same
 * percentage whether the party is three or nine, and the only way to set it
 * was one input per row, each with its own debounce and its own
 * recalculation.
 *
 * What these pin is the part that could lose money rather than the
 * convenience. Filling the blanks must not touch a percentage somebody
 * decided, replacing must only happen when it was asked for by name, and a
 * value typed into a single row afterwards must still win — because a
 * bulk tool that cannot be overridden is a pricing policy, not a shortcut.
 */
class JourneyMarkupBulkApplyTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seedPermissions();
    }

    /** Content authority plus the commercial one: the owner's own account. */
    private function pricingAdmin(): Admin
    {
        return $this->adminWith(
            'content.view',
            'content.update',
            'content.publish',
            'journey_pricing.view',
            'journey_pricing.update',
        );
    }

    /** The button lives on the pricing preview section's header. */
    private static function applyAction(): TestAction
    {
        return TestAction::make('applyMarkupToAll')->schemaComponent('pricing_preview');
    }

    private function edit(Journey $journey): Testable
    {
        return Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()]);
    }

    /** Every size from one to twelve, from one figure. */
    public function test_one_markup_fills_every_party_size(): void
    {
        $journey = Journey::factory()->create(['passenger_markups' => []]);

        $component = $this->edit($journey)
            ->callAction(self::applyAction(), ['markup' => '35', 'scope' => 'all']);

        foreach (range(1, 12) as $count) {
            $component->assertFormSet(['passenger_markups.'.$count => '35']);
        }
    }

    /**
     * "Only the sizes with no markup yet" is the default, and it leaves a
     * decision somebody already made exactly where it was.
     */
    public function test_filling_the_blanks_preserves_markups_already_configured(): void
    {
        $journey = Journey::factory()->create([
            'passenger_markups' => ['1' => '80.00', '2' => '60.00'],
        ]);

        $component = $this->edit($journey)
            ->callAction(self::applyAction(), ['markup' => '35', 'scope' => 'blank']);

        $component->assertFormSet(['passenger_markups.1' => '80.00'])
            ->assertFormSet(['passenger_markups.2' => '60.00']);

        foreach (range(3, 12) as $count) {
            $component->assertFormSet(['passenger_markups.'.$count => '35']);
        }
    }

    /** Replacing happens only when it is the choice that was made. */
    public function test_replacing_every_value_is_an_explicit_choice(): void
    {
        $journey = Journey::factory()->create([
            'passenger_markups' => ['1' => '80.00', '4' => '60.00'],
        ]);

        $this->edit($journey)
            ->callAction(self::applyAction(), ['markup' => '35', 'scope' => 'all'])
            ->assertFormSet(['passenger_markups.1' => '35'])
            ->assertFormSet(['passenger_markups.4' => '35']);
    }

    /** A single size can still be overridden after the bulk apply. */
    public function test_an_individual_size_can_be_overridden_afterwards(): void
    {
        $journey = Journey::factory()->create(['passenger_markups' => []]);

        $this->edit($journey)
            ->callAction(self::applyAction(), ['markup' => '35', 'scope' => 'all'])
            // Set the way the preview table's own input sets it — the Blade
            // row binds wire:model to this exact path. Filament's fillForm()
            // helper treats a numeric-keyed array as a repeater and unsets
            // the keys it was not given, which no browser does.
            ->set('data.passenger_markups.9', '55')
            ->assertFormSet(['passenger_markups.9' => '55'])
            ->assertFormSet(['passenger_markups.8' => '35']);
    }

    /** And the override is what gets saved. */
    public function test_the_applied_and_overridden_values_are_what_save(): void
    {
        $journey = Journey::factory()->create(['passenger_markups' => []]);

        $this->edit($journey)
            ->callAction(self::applyAction(), ['markup' => '35', 'scope' => 'all'])
            ->set('data.passenger_markups.9', '55')
            ->call('save')
            ->assertHasNoFormErrors();

        $saved = $journey->fresh()->passenger_markups;

        // Normalised to two decimals by the model on save, as every markup
        // always has been: this changes no rounding.
        $this->assertSame('55.00', (string) ($saved[9] ?? $saved['9'] ?? null));
        $this->assertSame('35.00', (string) ($saved[8] ?? $saved['8'] ?? null));
        $this->assertSame('35.00', (string) ($saved[1] ?? $saved['1'] ?? null));
    }

    /**
     * Nothing above twelve is created by this. The form configures the
     * single-vehicle sizes; a party of fourteen is priced on request and
     * must not become bookable by passing through this screen.
     */
    public function test_no_party_size_above_twelve_is_given_a_markup(): void
    {
        $journey = Journey::factory()->create(['passenger_markups' => []]);

        $this->edit($journey)
            ->callAction(self::applyAction(), ['markup' => '35', 'scope' => 'all'])
            ->call('save')
            ->assertHasNoFormErrors();

        $saved = $journey->fresh()->passenger_markups ?? [];

        foreach (range(13, 16) as $count) {
            $this->assertArrayNotHasKey($count, $saved);
            $this->assertArrayNotHasKey((string) $count, $saved);
        }
    }

    /** A markup larger than one somebody mistyped is still refused. */
    public function test_the_value_is_validated_like_any_other_markup(): void
    {
        $journey = Journey::factory()->create(['passenger_markups' => []]);

        $this->edit($journey)
            ->callAction(self::applyAction(), ['markup' => '-5', 'scope' => 'all'])
            ->assertHasActionErrors(['markup']);
    }

    /**
     * The button belongs to the commercial authority, like every other
     * control on this section.
     */
    public function test_an_administrator_without_pricing_authority_does_not_see_it(): void
    {
        $journey = Journey::factory()->create(['passenger_markups' => []]);

        // Content authority without the commercial one: may rewrite the
        // journey's words, may not decide what it sells for.
        $editor = $this->adminWith(
            'content.view',
            'content.update',
            'journey_pricing.view',
        );

        Livewire::actingAs($editor, 'admin')
            ->test(EditJourney::class, ['record' => $journey->getRouteKey()])
            ->assertActionDoesNotExist(self::applyAction());
    }
}
