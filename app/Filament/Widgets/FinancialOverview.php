<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\DriverResource;
use App\Filament\Resources\JourneyBookingResource;
use App\Filament\Resources\JourneyDepartureResource;
use App\Models\DriverMonthlyStatement;
use App\Services\Journeys\JourneyDashboardFinancials;
use App\Services\Transportation\DriverLedger;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class FinancialOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 3;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected int|array|null $columns = ['default' => 1, '@lg' => 2];

    public static function canView(): bool
    {
        return self::journeyFinancials() || self::driverFinancials();
    }

    private static function journeyFinancials(): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')
            && (JourneyBookingResource::canViewAny() || JourneyDepartureResource::canViewAny());
    }

    private static function driverFinancials(): bool
    {
        return DriverResource::canViewAny() && (bool) auth('admin')->user()?->can('viewAny', DriverMonthlyStatement::class);
    }

    public function getHeading(): ?string
    {
        return __('operations.financial_overview');
    }

    protected function getStats(): array
    {
        $stats = [];
        if (self::journeyFinancials()) {
            $financials = app(JourneyDashboardFinancials::class);
            if (JourneyBookingResource::canViewAny()) {
                $customers = $financials->customers();
                $stats['customers'] = Stat::make(__('operations.customer_balances'), Money::formatWithCurrency($customers['outstanding']))
                    ->description(__('operations.customer_scope', ['count' => $customers['unknown']]))
                    ->url(JourneyBookingResource::getUrl('index', ['filters' => ['outstanding_customers' => ['isActive' => true]]]));
            }
            if (JourneyDepartureResource::canViewAny()) {
                $stats['guide'] = Stat::make(__('operations.guide_payable'), Egp::formatWithCurrency($financials->guides()))
                    ->description(__('operations.guide_scope'))
                    ->url(JourneyDepartureResource::getUrl('index', ['filters' => ['unpaid_guides' => ['isActive' => true]]]));

            }
        }
        if (self::driverFinancials()) {
            $ledger = app(DriverLedger::class);
            $balances = $ledger->balances(null);
            $stats['receivables'] = Stat::make(__('operations.driver_cash'), Money::formatWithCurrency($balances->companyReceivable))
                ->description(__('operations.custody_scope'))->url(DriverResource::getUrl('index'));
            $stats['transportation'] = Stat::make(__('operations.transportation_payable'), Egp::formatWithCurrency($balances->journeyTransportationPayableEgp))
                ->description(__('operations.earned_only'))->url(DriverResource::getUrl('index'));
        }

        return array_values(array_filter([
            $stats['customers'] ?? null,
            $stats['receivables'] ?? null,
            $stats['transportation'] ?? null,
            $stats['guide'] ?? null,
        ]));
    }
}
