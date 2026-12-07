<?php

namespace Tests\Feature\Journeys;

use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Services\Journeys\JourneyExtras;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The three guide configurations, held open.
 *
 * A journey may run with no guide, with a guide included in its price, or
 * with a guide the customer chooses and pays for. All three are approved
 * business rules, and all three are decided by ONE stable opaque key on the
 * journey plus which of the journey's two lists that key's row is in —
 * never by a classification, a name, a literal key or a flag on the row.
 *
 * The Batch 2 report mis-described this: it said the guide selector offers
 * only mandatory rows. It does not, and must not. These tests exist so that
 * sentence can never become true by accident — they fix the three
 * configurations and the one money rule that follows from them, which is
 * that the guide's fee is entered once and counted once.
 */
class JourneyGuideServiceConfigurationsTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private function extras(): JourneyExtras
    {
        return app(JourneyExtras::class);
    }

    private function pricingAdmin()
    {
        return $this->adminWith('content.view', 'content.update', 'journey_pricing.view', 'journey_pricing.update');
    }

    /**
     * The guide select's options, as the form actually offers them.
     *
     * @return array<string, string>
     */
    private function guideOptions(Journey $journey): array
    {
        $component = Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getKey()])
            ->assertSuccessful();

        $field = $component->instance()->getSchema('form')?->getComponent(
            fn ($component): bool => method_exists($component, 'getName')
                && $component->getName() === 'guide_service_item_key',
        );

        return $field?->getOptions() ?? [];
    }

    // ── The selector offers every row, not only the mandatory ones ───────

    /** An optional row is selectable as the guide's service. */
    public function test_the_selector_offers_an_optional_expense_row(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();

        $options = $this->guideOptions($journey);

        $this->assertArrayHasKey('item_guide', $options, 'The optional guide row must be selectable.');
        $this->assertStringContainsString(__('journey_setup.kind_optional'), $options['item_guide']);
    }

    /** A mandatory row is selectable as the guide's service. */
    public function test_the_selector_offers_a_mandatory_expense_row(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->create();

        $options = $this->guideOptions($journey);

        $this->assertArrayHasKey('item_guide', $options);
        $this->assertStringContainsString(__('journey_setup.kind_mandatory'), $options['item_guide']);
    }

    /** Running without a guide is an option the owner can pick, not a blank. */
    public function test_the_selector_offers_running_without_a_guide(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->create();

        $this->assertSame(__('journey_setup.guide_none'), $this->guideOptions($journey)[''] ?? null);
    }

    /**
     * Both kinds at once, so the selector cannot be narrowed to one of them
     * without this failing.
     */
    public function test_the_selector_offers_mandatory_and_optional_rows_together(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->create();
        $journey->forceFill([
            'booking_options' => [[
                'key' => 'item_private_guide',
                'label' => ['en' => 'Private guide upgrade'],
                'cost_egp' => '2500.00',
                'basis' => 'per_booking',
                'enabled' => true,
                'selling_price_usd' => '60.00',
            ]],
        ])->save();

        $options = $this->guideOptions($journey->fresh());

        $this->assertArrayHasKey('item_guide', $options);
        $this->assertArrayHasKey('item_private_guide', $options);
    }

    // ── 1. A mandatory guide is required where applicable ────────────────

    public function test_a_mandatory_guide_applies_whatever_the_customer_chose(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->create();

        $this->assertTrue($this->extras()->hasGuideService($journey));
        $this->assertFalse($this->extras()->isGuideServiceOptional($journey));
        $this->assertTrue($this->extras()->guideServiceApplies($journey, []));
        $this->assertTrue($this->extras()->guideServiceApplies($journey, ['item_meals']));
    }

    /** And the departure owes an agreed fee for it. */
    public function test_a_departure_of_a_mandatory_guide_journey_owes_a_guide_fee(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $departure = JourneyDeparture::factory()
            ->for(Journey::factory()->withOperatingCosts())
            ->create(['agreed_transportation_fee_egp' => '6000.00', 'agreed_guide_fee_egp' => null]);

        $this->assertTrue($departure->requiresGuideService());
        $this->assertTrue($departure->hasUnagreedFees(), 'A guide that applies and has no agreed fee is unagreed.');
    }

    // ── 2. An optional guide becomes applicable when selected ────────────

    public function test_an_optional_guide_applies_once_the_customer_picks_it(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();

        $this->assertTrue($this->extras()->hasGuideService($journey));
        $this->assertTrue($this->extras()->isGuideServiceOptional($journey));
        $this->assertTrue($this->extras()->guideServiceApplies($journey, ['item_guide']));
    }

    public function test_a_departure_whose_booking_chose_the_guide_requires_one(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();
        $departure = JourneyDeparture::factory()->for($journey)->create();

        $booking = JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
        ]);
        $this->chooseOption($booking, 'item_guide');

        $this->assertTrue($departure->fresh()->requiresGuideService());
    }

    // ── 3. An unselected optional guide creates no obligation ────────────

    public function test_an_optional_guide_nobody_chose_creates_no_obligation(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();

        $this->assertFalse($this->extras()->guideServiceApplies($journey, []));
        $this->assertFalse($this->extras()->guideServiceApplies($journey, ['item_meals']));
    }

    public function test_a_departure_nobody_chose_the_guide_on_owes_no_guide_fee(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();
        $departure = JourneyDeparture::factory()->for($journey)->create([
            'agreed_transportation_fee_egp' => '6000.00',
            'agreed_guide_fee_egp' => null,
        ]);

        JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
        ]);

        $fresh = $departure->fresh();

        $this->assertFalse($fresh->requiresGuideService());
        $this->assertFalse($fresh->hasUnagreedFees(), 'No guide was chosen, so no guide fee is missing.');
    }

    /** And the reconciliation shows no guide line at all — not a zero. */
    public function test_an_unchosen_optional_guide_has_no_reconciliation_line(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();
        $departure = JourneyDeparture::factory()->for($journey)->create();
        JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
        ]);

        $lines = app(JourneyDepartureReconciliation::class)->lines($departure->fresh());

        $this->assertSame(
            [],
            array_values(array_filter($lines, fn (array $line): bool => $line['source'] === JourneyDepartureReconciliation::SOURCE_GUIDE)),
        );
    }

    // ── 4. A journey without a guide remains supported ───────────────────

    public function test_a_journey_without_a_guide_owes_nothing_for_one(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->withoutGuideService()->create();

        $this->assertFalse($this->extras()->hasGuideService($journey));
        $this->assertFalse($this->extras()->isGuideServiceOptional($journey));
        $this->assertFalse($this->extras()->guideServiceApplies($journey, ['item_guide']));
    }

    public function test_a_departure_of_a_guideless_journey_has_no_unagreed_guide_fee(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $departure = JourneyDeparture::factory()
            ->for(Journey::factory()->withOperatingCosts()->withoutGuideService())
            ->create(['agreed_transportation_fee_egp' => '6000.00', 'agreed_guide_fee_egp' => null]);

        $this->assertFalse($departure->requiresGuideService());
        $this->assertFalse($departure->hasUnagreedFees());
    }

    // ── 5. The guide fee is entered once and counted once ────────────────

    /**
     * The guide's amount has one owner: the agreed fee on the departure.
     * The expense form must not offer the same key, or the same money would
     * be subtracted twice.
     */
    public function test_the_guide_service_cannot_also_be_recorded_as_an_expense(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $departure = JourneyDeparture::factory()
            ->for(Journey::factory()->withOperatingCosts())
            ->create();

        $reconciliation = app(JourneyDepartureReconciliation::class);

        $this->assertFalse($reconciliation->isEnterableAsExpense($departure, 'item_guide'));
        $this->assertTrue($reconciliation->isEnterableAsExpense($departure, 'item_meals'));
    }

    /** An optional guide that WAS chosen is one line, and only one. */
    public function test_a_chosen_optional_guide_produces_exactly_one_guide_line(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();
        $departure = JourneyDeparture::factory()->for($journey)->create([
            'agreed_guide_fee_egp' => '3000.00',
        ]);

        $booking = JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
        ]);
        $this->chooseOption($booking, 'item_guide');

        $lines = app(JourneyDepartureReconciliation::class)->lines($departure->fresh());
        $guideLines = array_values(array_filter(
            $lines,
            fn (array $line): bool => $line['source'] === JourneyDepartureReconciliation::SOURCE_GUIDE,
        ));

        $this->assertCount(1, $guideLines);
        $this->assertSame('3000.00', (string) $guideLines[0]['actual_egp']);
    }

    /** A mandatory guide is one line too, however many bookings merged. */
    public function test_a_mandatory_guide_produces_exactly_one_guide_line_for_a_merged_departure(): void
    {
        $this->seedPermissions();
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->create();
        $departure = JourneyDeparture::factory()->for($journey)->create([
            'agreed_guide_fee_egp' => '3000.00',
        ]);

        // Two adults each, stated rather than left to the factory's random
        // party: three random parties can add up to twelve travellers, and
        // this journey has no minibus cost, so the budget could not be built
        // and the test failed for a reason that had nothing to do with
        // guides. It failed only in the runs where the dice came up large.
        JourneyBooking::factory()->count(3)->for($journey)->create([
            'journey_departure_id' => $departure->getKey(),
            'travel_date' => $departure->departure_date,
            'adults_count' => 2,
            'children_count' => 0,
        ]);

        $guideLines = array_values(array_filter(
            app(JourneyDepartureReconciliation::class)->lines($departure->fresh()),
            fn (array $line): bool => $line['source'] === JourneyDepartureReconciliation::SOURCE_GUIDE,
        ));

        $this->assertCount(1, $guideLines, 'One departure buys one guide, whatever merged into it.');
    }

    /**
     * Record the customer's choice of an extra the way the booking stores
     * it: on the immutable original breakdown, not as a flag.
     */
    private function chooseOption(JourneyBooking $booking, string $key): void
    {
        $breakdown = $booking->original_price_breakdown ?? [];
        $breakdown['cost_model']['costs_egp']['additional_expenses'][] = [
            'key' => $key,
            'selected_option' => true,
        ];

        $booking->forceFill(['original_price_breakdown' => $breakdown])->save();
    }
}
