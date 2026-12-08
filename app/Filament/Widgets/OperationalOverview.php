<?php

namespace App\Filament\Widgets;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Filament\Resources\JourneyBookingResource;
use App\Filament\Resources\JourneyDepartureResource;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyOperationalQueries;
use App\Support\Journeys\JourneyBusinessDate;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class OperationalOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return JourneyBookingResource::canViewAny() || JourneyDepartureResource::canViewAny();
    }

    public function getHeading(): ?string
    {
        return __('operations.operational_overview');
    }

    protected function getStats(): array
    {
        $stats = [];
        if (JourneyBookingResource::canViewAny()) {
            $stats[] = Stat::make(__('operations.pending'), JourneyOperationalQueries::pending(JourneyBooking::query())->count())
                ->description(__('operations.pending_scope'))->color('warning')
                ->url(JourneyBookingResource::getUrl('index', ['filters' => ['pending_confirmation' => ['isActive' => true]]]));
            $stats[] = Stat::make(__('operations.awaiting_departure'), JourneyOperationalQueries::awaitingDeparture(JourneyBooking::query())->count())
                ->description(__('operations.all_dates_overdue'))->color('warning')
                ->url(JourneyBookingResource::getUrl('index', ['filters' => ['awaiting_departure' => ['isActive' => true]]]));
        }
        if (JourneyDepartureResource::canViewAny()) {
            $today = JourneyOperationalQueries::today(JourneyDeparture::query());
            $completed = (clone $today)->where('status', JourneyDepartureStatus::Completed)->count();
            $stats[] = Stat::make(__('operations.today_departures'), $today->count())
                ->description(__('operations.today_scope', ['date' => JourneyBusinessDate::today()->translatedFormat('j F Y'), 'count' => $completed]))
                ->url(JourneyDepartureResource::getUrl('index', ['filters' => ['today' => ['isActive' => true]]]));
            $stats[] = Stat::make(__('operations.preparation'), app(JourneyOperationalQueries::class)->needingPreparation(JourneyDeparture::query())->count())
                ->description(__('operations.all_active_dates'))->color('warning')
                ->url(JourneyDepartureResource::getUrl('index', ['filters' => ['preparation' => ['isActive' => true]]]));
        }

        return $stats;
    }
}
