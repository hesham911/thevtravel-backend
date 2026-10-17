<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\DashboardStatsOverview;
use App\Filament\Widgets\TodayBookingsTable;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Widgets\Widget;
use Filament\Widgets\WidgetConfiguration;

/**
 * The admin landing page: today's operational numbers on top, today's
 * bookings underneath. Widgets are listed here explicitly rather than
 * discovered so the layout order is fixed and nothing (such as Filament's
 * own account/info cards) creeps in alongside them.
 */
class Dashboard extends BaseDashboard
{
    /**
     * @return array<class-string<Widget> | WidgetConfiguration>
     */
    public function getWidgets(): array
    {
        return [
            DashboardStatsOverview::class,
            TodayBookingsTable::class,
        ];
    }

    /**
     * Both widgets span the full width, so a single-column grid is the
     * honest description of the layout; the stats card row handles its own
     * responsive columns.
     *
     * @return int | array<string, ?int>
     */
    public function getColumns(): int|array
    {
        return 1;
    }
}
