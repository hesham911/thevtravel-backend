<?php

namespace Tests\Feature;

use App\Filament\Pages\Dashboard;
use App\Filament\Resources\DriverResource\Pages\ViewDriver;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\JourneyDepartureResource\Pages\ListJourneyDepartures;
use App\Filament\Widgets\FinancialOverview;
use App\Filament\Widgets\OperationalOverview;
use App\Filament\Widgets\UpcomingDepartures;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Analytics\TodayWebsiteVisits;
use App\Services\Journeys\JourneyDashboardFinancials;
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Services\Journeys\JourneyOperationalQueries;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class Batch4PerformanceTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    public function test_complete_dataset_filters_paginate_correctly_with_bounded_hydration_and_measured_queries(): void
    {
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->adminWith('journey_bookings.view', 'journey_departures.view', 'journey_bookings.view_financials', 'driver_settlements.view', 'drivers.view', 'contact_messages.view', 'reports.view'), 'admin');
        $this->mock(TodayWebsiteVisits::class)->shouldReceive('sessions')->andReturn(null);
        $this->freezeTime();
        $journey = $this->publishedJourney();
        $driver = Driver::factory()->create();
        $metrics = [];
        foreach ([120, 240] as $size) {
            for ($i = 0; $i < 120; $i++) {
                $departure = JourneyDeparture::factory()->for($journey)->on(now()->toDateString())->create();
                JourneyBooking::factory()->for($journey)->create([
                    'status' => 'confirmed', 'booking_type' => 'group', 'adults_count' => 4,
                    'journey_departure_id' => $departure->id, 'final_price_amount' => '200',
                ]);
            }
            JourneyDepartureWorkspace::flush();
            app()->forgetInstance(JourneyOperationalQueries::class);
            app()->forgetInstance(JourneyDashboardFinancials::class);
            $metrics[$size]['operational_widget'] = $this->measure(fn () => Livewire::test(OperationalOverview::class)->assertOk());
            $metrics[$size]['upcoming_widget'] = $this->measure(fn () => Livewire::test(UpcomingDepartures::class)->assertOk());
            $metrics[$size]['financial_widget'] = $this->measure(fn () => Livewire::test(FinancialOverview::class)->assertOk());
            $metrics[$size]['departure_list'] = $this->measure(fn () => Livewire::test(ListJourneyDepartures::class)->assertOk());
            $metrics[$size]['booking_list'] = $this->measure(fn () => Livewire::test(ListJourneyBookings::class)->assertOk());
            $metrics[$size]['driver_detail'] = $this->measure(fn () => Livewire::test(ViewDriver::class, ['record' => $driver->id])->assertOk());
            app(JourneyOperationalQueries::class)->flush();
            app(JourneyDashboardFinancials::class)->flush();
            JourneyDepartureWorkspace::flush();
            $metrics[$size]['dashboard'] = $this->measure(fn () => Livewire::withoutLazyLoading()
                ->test(Dashboard::class)->assertOk()
                ->assertSee('Operational overview')->assertSee('Financial overview')->assertSee('Expense reconciliation')
                ->assertSee('Support Messages')->assertSee('Analytics unavailable'));
            $filtered = app(JourneyOperationalQueries::class)->needingPreparation(JourneyDeparture::query())->paginate(10, ['*'], 'page', 2);
            $this->assertSame($size, $filtered->total());
            $this->assertCount(10, $filtered->items());
            $this->assertSame((string) ($size * 200).'.00', app(JourneyDashboardFinancials::class)->customers()['outstanding']);
            foreach ($metrics[$size] as $measurement) {
                $this->assertLessThan(150, $measurement['queries'], json_encode($metrics));
            }
        }
        foreach (['departure_list', 'booking_list', 'driver_detail'] as $surface) {
            $this->assertLessThanOrEqual($metrics[120][$surface]['queries'] + 5, $metrics[240][$surface]['queries']);
        }
        fwrite(STDERR, '\nBATCH4_PERFORMANCE '.json_encode($metrics).PHP_EOL);
    }

    /** @return array{queries: int, milliseconds: int} */
    private function measure(callable $render): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $start = hrtime(true);
        try {
            $render();

            return ['queries' => count(DB::getQueryLog()), 'milliseconds' => (int) ((hrtime(true) - $start) / 1000000)];
        } finally {
            DB::disableQueryLog();
        }
    }
}
