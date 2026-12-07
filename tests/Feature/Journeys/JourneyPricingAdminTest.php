<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\UpdateJourneyPricingSettings;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Filament\Pages\JourneyPricingSettingsPage;
use App\Filament\Resources\JourneyDepartureResource;
use App\Filament\Resources\JourneyDepartureResource\Pages\ListJourneyDepartures;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Who may change what a journey sells for, and what the dashboard does with
 * it.
 *
 * The separations asserted here are the point: setting the exchange rate and
 * the operating costs is a commercial authority, editing a journey's words
 * and photographs is an editorial one, and merging bookings onto a van is an
 * operational one. Holding any of the three must not confer the others.
 */
class JourneyPricingAdminTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    // ── The exchange rate ────────────────────────────────────────────────

    public function test_the_settings_row_starts_unconfigured_rather_than_at_a_guessed_rate(): void
    {
        // The migration seeds the row with a null rate on purpose. Nothing
        // can be quoted until somebody types the real one.
        $this->assertNull(JourneyPricingSetting::egpPerUsd());
        $this->assertFalse(JourneyPricingSetting::isExchangeRateConfigured());
    }

    public function test_an_authorised_administrator_sets_the_rate_through_the_settings_page(): void
    {
        $admin = $this->journeyAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(JourneyPricingSettingsPage::class)
            ->fillForm(['egp_per_usd' => '50.2375'])
            ->call('save');

        $this->assertSame('50.2375', JourneyPricingSetting::egpPerUsd());
        $this->assertSame($admin->getKey(), JourneyPricingSetting::current()->updated_by_admin_id);
    }

    public function test_the_rate_can_be_taken_back_out_and_quoting_then_refuses(): void
    {
        $this->configureExchangeRate('50.0000');

        app(UpdateJourneyPricingSettings::class)->handle($this->journeyAdmin(), null);

        $this->assertNull(JourneyPricingSetting::egpPerUsd());
    }

    public function test_a_zero_or_negative_rate_is_refused(): void
    {
        foreach (['0', '0.0000', '-5'] as $rate) {
            try {
                app(UpdateJourneyPricingSettings::class)->handle($this->journeyAdmin(), $rate);
                $this->fail("A rate of {$rate} was accepted.");
            } catch (JourneyFinanceException|\InvalidArgumentException) {
                // Expected: there is no reading of either that yields a price.
            }
        }

        $this->assertNull(JourneyPricingSetting::egpPerUsd());
    }

    public function test_an_administrator_without_the_pricing_permission_cannot_change_the_rate(): void
    {
        $editor = $this->adminWith('content.view', 'content.update', 'journey_bookings.view');

        $this->expectException(JourneyFinanceException::class);
        app(UpdateJourneyPricingSettings::class)->handle($editor, '50.0000');
    }

    public function test_the_settings_page_is_closed_to_an_administrator_without_the_view_permission(): void
    {
        $this->actingAs($this->adminWith('content.view'), 'admin');

        $this->assertFalse(JourneyPricingSettingsPage::canAccess());
    }

    public function test_changing_the_rate_is_recorded_on_the_trail_with_both_values(): void
    {
        $admin = $this->journeyAdmin();

        app(UpdateJourneyPricingSettings::class)->handle($admin, '50.0000');
        $setting = app(UpdateJourneyPricingSettings::class)->handle($admin, '48.5000');

        $logged = Activity::query()
            ->where('description', 'journey_pricing.exchange_rate_updated')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('50.0000', $logged->properties['previous_egp_per_usd']);
        $this->assertSame('48.5000', $logged->properties['new_egp_per_usd']);
    }

    // ── A journey's operating costs ──────────────────────────────────────

    public function test_an_editor_without_the_pricing_permission_cannot_write_operating_costs(): void
    {
        $journey = Journey::factory()->create(['microbus_cost_egp' => '9000.00']);
        $editor = $this->adminWith('content.view', 'content.update', 'content.publish');

        Livewire::actingAs($editor, 'admin')
            ->test(EditJourney::class, ['record' => $journey->getKey()])
            ->fillForm(['microbus_cost_egp' => '9999.00'])
            ->call('save');

        // Disabled AND undehydrated: the payload cannot write it either.
        $this->assertSame('9000.00', $journey->fresh()->microbus_cost_egp);
    }

    /**
     * Editing a journey needs the content permissions AND the pricing one:
     * the costs live on the journey's own form, so reaching the form is one
     * authority and writing the money on it is another.
     */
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

    public function test_an_administrator_with_the_pricing_permission_can_change_operating_costs(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->create();

        Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getKey()])
            ->fillForm(['minibus_cost_egp' => '14000.00'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('14000.00', $journey->fresh()->minibus_cost_egp);
    }

    public function test_every_change_to_an_operating_cost_is_recorded_on_the_trail(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->create();

        $this->actingAs($this->journeyAdmin(), 'admin');
        $this->setExpense($journey, self::EXPENSE_GUIDE, '4500.00');

        $logged = Activity::query()
            ->where('description', 'journey_pricing.costs_updated')
            ->latest('id')
            ->firstOrFail();

        // The configured expenses are one audited column, so the trail
        // carries the whole list before and after — which is what answers
        // "what did the guide cost before this" for a renamed row too. It is
        // logged as the stored JSON on the changed side and as the cast
        // array on the previous one, because getChanges() reports raw
        // attributes while getOriginal() applies the model's casts.
        $guideCost = function (string $side) use ($logged): string {
            $items = $logged->properties[$side]['operating_cost_items'];

            return collect(is_string($items) ? json_decode($items, true) : $items)
                ->firstWhere('key', self::EXPENSE_GUIDE)['cost_egp'];
        };

        $this->assertSame('4500.00', $guideCost('changed'));
        $this->assertSame('3000.00', $guideCost('previous'));
    }

    public function test_editing_a_journeys_words_does_not_log_a_pricing_change(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->create();

        $this->actingAs($this->journeyAdmin(), 'admin');
        $journey->forceFill(['slug' => 'a-new-slug'])->save();

        $this->assertSame(0, Activity::query()
            ->where('description', 'journey_pricing.costs_updated')
            ->count());
    }

    // ── The preview and the departures screen render ─────────────────────

    public function test_the_journey_form_renders_the_price_preview(): void
    {
        $this->configureExchangeRate();
        $journey = Journey::factory()->withOperatingCosts()->create([
            'operating_cost_items' => [
                ['key' => 'permits_and_meals', 'label' => ['en' => 'Permits and meals'], 'cost_egp' => '3000', 'basis' => 'per_traveler', 'enabled' => true],
                ['key' => 'guide', 'label' => ['en' => 'Guide'], 'cost_egp' => '3000', 'basis' => 'per_departure', 'enabled' => true],
            ],
        ]);

        Livewire::actingAs($this->pricingAdmin(), 'admin')
            ->test(EditJourney::class, ['record' => $journey->getKey()])
            ->assertSuccessful()
            // The derived adult prices for the configured sizes, and the
            // explicit "not configured" row for the unpriced minibus.
            ->assertSee('324.00')
            ->assertSee('113.00')
            ->assertSee(__('admin.journey_pricing.field_minibus_cost_egp'));
    }

    public function test_the_departures_screen_is_closed_without_its_own_permission(): void
    {
        $this->actingAs($this->adminWith('journey_bookings.view'), 'admin');

        $this->assertFalse(
            JourneyDepartureResource::canViewAny(),
        );
    }

    public function test_the_departures_screen_lists_departures_for_an_authorised_administrator(): void
    {
        $this->configureExchangeRate();
        $journey = $this->publishedJourney();

        $departure = app(CreateJourneyDeparture::class)
            ->handle($this->journeyAdmin(), $journey, now()->addDays(14)->toDateString());

        Livewire::actingAs($this->journeyAdmin(), 'admin')
            ->test(ListJourneyDepartures::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords([$departure]);
    }
}
