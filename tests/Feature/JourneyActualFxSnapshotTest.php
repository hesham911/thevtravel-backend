<?php

namespace Tests\Feature;

use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyActualFxSnapshotTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private function departure(): JourneyDeparture
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->create();
        JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->id, 'adults_count' => 4,
            'original_price_amount' => '600.00', 'booking_type' => 'group',
        ]);

        return $departure;
    }

    public function test_filament_records_explicit_fx_and_displays_stable_cost_and_profit(): void
    {
        $departure = $this->departure();
        $this->actingAs($this->journeyAdmin(), 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->id])
            ->callAction('recordDepartureActualCosts', [
                'actual_vehicle_cost_egp' => '24000.00', 'actual_egp_per_usd' => '50.0000',
            ])->assertHasNoActionErrors()->assertNotified();
        $before = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('480.00', $before->actualCostUsd);
        $this->assertSame('120.00', $before->actualProfitUsd());
        $this->configureExchangeRate('60.0000');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->id])
            ->assertOk()->assertSee('$480.00')->assertSee('$120.00')->assertSee('50.0000');

        $after = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('480.00', $after->actualCostUsd);
        $this->assertSame('120.00', $after->actualProfitUsd());
        $this->assertSame('24000.00', $after->actualCostEgp);
        $this->assertSame('50.0000', $after->actualEgpPerUsd);
        $this->assertNotNull($departure->fresh()->actual_costs_recorded_at);
    }

    public function test_legacy_unknown_fx_is_reported_for_reconciliation_and_cannot_be_silently_replaced(): void
    {
        $departure = $this->departure();
        $departure->forceFill(['actual_vehicle_cost_egp' => '24000.00'])->save();
        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertNull($economics->actualCostUsd);
        $this->assertNull($economics->actualProfitUsd());
        $this->assertContains(__('admin.journey_departures.actual_fx_reconciliation'), $economics->warnings);
        $this->actingAs($this->journeyAdmin(), 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->id])
            ->assertOk()->assertSee(__('admin.journey_departures.actual_fx_reconciliation'));

        $this->expectException(JourneyDepartureException::class);
        app(UpdateJourneyDeparture::class)->recordActualCosts($this->journeyAdmin(), $departure, vehicleCost: '24000', egpPerUsd: '60');
    }

    public function test_cost_correction_keeps_fx_and_audits_every_previous_component(): void
    {
        $departure = $this->departure();
        $action = app(UpdateJourneyDeparture::class);
        $action->recordActualCosts($this->journeyAdmin(), $departure, vehicleCost: '24000', notes: 'First evidence', egpPerUsd: '50');
        $recordedAt = $departure->actual_costs_recorded_at->toDateTimeString();
        $this->configureExchangeRate('60');
        $action->recordActualCosts($this->journeyAdmin(), $departure, vehicleCost: '25000', notes: 'Corrected invoice');

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('500.00', $economics->actualCostUsd);
        $this->assertSame('100.00', $economics->actualProfitUsd());
        $this->assertSame($recordedAt, $departure->actual_costs_recorded_at->toDateTimeString());
        $audit = Activity::query()->where('description', 'journey_departure.actual_costs_recorded')->orderByDesc('id')->firstOrFail();
        $this->assertSame('24000.00', $audit->properties['previous']['actual_vehicle_cost_egp']);
        $this->assertSame('First evidence', $audit->properties['previous']['actual_cost_notes']);
        $this->assertSame('25000.00', $audit->properties['recorded']['actual_vehicle_cost_egp']);
        $this->assertSame('50.0000', $audit->properties['recorded']['actual_egp_per_usd']);
    }

    public function test_recorded_rate_cannot_be_overwritten(): void
    {
        $departure = $this->departure();
        $action = app(UpdateJourneyDeparture::class);
        $action->recordActualCosts($this->journeyAdmin(), $departure, vehicleCost: '24000', egpPerUsd: '50');

        $this->expectException(JourneyDepartureException::class);
        $action->recordActualCosts($this->journeyAdmin(), $departure, vehicleCost: '24000', egpPerUsd: '60');
    }

    public function test_an_empty_cost_form_does_not_freeze_an_unrecorded_rate(): void
    {
        $departure = $this->departure();
        app(UpdateJourneyDeparture::class)->recordActualCosts($this->journeyAdmin(), $departure, egpPerUsd: '50');
        $this->assertNull($departure->fresh()->actual_egp_per_usd);
        $this->assertNull($departure->fresh()->actual_costs_recorded_at);
        $this->assertNull($departure->fresh()->actualCostEgp());
    }

    public function test_recording_requires_an_explicit_rate_instead_of_using_the_global_setting(): void
    {
        $departure = $this->departure();

        $this->expectException(JourneyDepartureException::class);
        app(UpdateJourneyDeparture::class)->recordActualCosts($this->journeyAdmin(), $departure, vehicleCost: '24000');
    }
}
