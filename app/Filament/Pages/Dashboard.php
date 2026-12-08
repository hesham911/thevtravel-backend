<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\DashboardStatsOverview;
use App\Filament\Widgets\FinancialOverview;
use App\Filament\Widgets\OperationalOverview;
use App\Filament\Widgets\ReconciliationOverview;
use App\Filament\Widgets\UpcomingDepartures;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

/**
 * The admin landing page: today's operational numbers. Widgets are listed
 * here explicitly rather than discovered so the layout order is fixed and
 * nothing (such as Filament's own account/info cards) creeps in alongside
 * them.
 */
class Dashboard extends BaseDashboard
{
    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        return [
            OperationalOverview::class,
            UpcomingDepartures::class,
            FinancialOverview::class,
            ReconciliationOverview::class,
            DashboardStatsOverview::class,
        ];
    }

    /**
     * The widget spans the full width, so a single-column grid is the honest
     * description of the layout; the stats card row handles its own
     * responsive columns.
     *
     * @return int | array<string, ?int>
     */
    public function getColumns(): int|array
    {
        return 1;
    }
}
