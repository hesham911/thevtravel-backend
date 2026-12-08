<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\JourneyDepartureResource;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyOperationalQueries;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ReconciliationOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 4;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected int|array|null $columns = 1;

    public static function canView(): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')
            && JourneyDepartureResource::canViewAny();
    }

    public function getHeading(): ?string
    {
        return __('operations.expense_reconciliation');
    }

    protected function getStats(): array
    {
        if (! self::canView()) {
            return [];
        }

        return [
            Stat::make(__('operations.reconciliation'), app(JourneyOperationalQueries::class)->unresolvedExpenses(JourneyDeparture::query(), true)->count())
                ->description(__('operations.completed_expenses_scope'))->color('warning')
                ->url(JourneyDepartureResource::getUrl('index', ['filters' => ['reconciliation' => ['isActive' => true]]])),
        ];
    }
}
