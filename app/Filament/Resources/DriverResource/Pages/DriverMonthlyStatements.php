<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\DTOs\Transportation\DriverMonthlyStatementData;
use App\Filament\Resources\DriverResource;
use App\Filament\Resources\DriverResource\Actions\DriverSettlementActions;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Services\Transportation\DriverStatementBuilder;
use App\Support\Transportation\Money;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;

/**
 * One driver's monthly statement, and the settlement workflow on it.
 *
 * A page under the driver rather than a top-level navigation item: a
 * statement is always a question about a particular driver, and the office
 * arrives here from their record.
 *
 * Nothing on this page is stored. Every figure is rebuilt from the ledger on
 * each render by DriverStatementBuilder, so a correction posted a minute ago
 * is already reflected and no screen can disagree with the books.
 *
 * The statement separates what happened during the selected month from what
 * was already outstanding when it began, and shows both the month-end and
 * the current balances. Nothing is settled by opening or closing it: every
 * financial action is an explicit button with its own confirmation.
 *
 * The selected period is in the URL, so a statement can be linked to and
 * reloaded — and the page re-reads the record on every property change,
 * since the balances it shows are only as current as the moment they were
 * read.
 */
class DriverMonthlyStatements extends Page
{
    protected static string $resource = DriverResource::class;

    protected string $view = 'filament.resources.driver-resource.pages.driver-monthly-statements';

    // Filament's own record trait rather than a hand-rolled property: it
    // resolves the route binding, re-resolves it on every Livewire request,
    // and re-runs canAccess() on hydration as well as on mount — so an
    // administrator whose permission is revoked mid-session loses the page
    // instead of keeping a live one.
    use InteractsWithRecord;

    protected static ?string $title = null;

    /** The selected period, kept in the URL so a statement can be linked to. */
    #[Url]
    public ?int $year = null;

    #[Url]
    public ?int $month = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        // Defaults to the current month in application time — the one an
        // administrator is almost always here to look at.
        $this->year ??= (int) now()->format('Y');
        $this->month ??= (int) now()->format('n');
    }

    /**
     * Two permissions are required, not one: this page is a driver's record
     * AND their books. Someone who may manage the roster has no business
     * reading what a driver is owed, and someone who may read the books
     * still reaches them through a driver they are allowed to see.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        $admin = auth('admin')->user();

        if ($admin === null || ! $admin->can('viewAny', DriverMonthlyStatement::class)) {
            return false;
        }

        $record = $parameters['record'] ?? null;

        return $record instanceof Driver
            ? $admin->can('view', $record)
            : $admin->can('viewAny', Driver::class);
    }

    /** Whether the link through to this page should be offered for a driver. */
    public static function canView(Driver $record): bool
    {
        return static::canAccess(['record' => $record]);
    }

    /** The driver whose statement this is, typed for the callers below. */
    public function driver(): Driver
    {
        /** @var Driver $driver */
        $driver = $this->getRecord();

        return $driver;
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.transportation_finance.section_monthly_statement');
    }

    public function getSubheading(): ?string
    {
        return $this->driver()->name.' · '.$this->statement()->statement->periodLabel();
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.transportation_finance.action_open_statements');
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return Heroicon::OutlinedDocumentCurrencyDollar;
    }

    /**
     * The assembled statement for the selected period.
     *
     * Built on demand rather than cached on the instance: the settlement
     * actions post to the ledger and Livewire re-renders afterwards, so a
     * memoised statement would show the figures from before the posting.
     */
    public function statement(): DriverMonthlyStatementData
    {
        return app(DriverStatementBuilder::class)->build(
            $this->driver(),
            $this->year ?? (int) now()->format('Y'),
            $this->month ?? (int) now()->format('n'),
        );
    }

    public function statementDetails(Schema $schema): Schema
    {
        $statement = $this->statement();
        $viewData = ['statement' => $statement, 'period' => $statement->statement];

        return $schema
            ->columns(1)
            ->components([
                View::make('filament.resources.driver-resource.pages.driver-statement-header')->viewData($viewData),
                Tabs::make(__('admin.view_tabs.details'))
                    ->id('driver-statement-details')
                    ->contained(false)
                    ->scrollable(false)
                    ->persistTabInQueryString('statement-tab')
                    ->tabs([
                        Tab::make(__('admin.view_tabs.summary'))
                            ->key('summary')
                            ->schema([
                                View::make('filament.resources.driver-resource.pages.driver-statement-summary')->viewData($viewData),
                            ]),
                        Tab::make(__('admin.view_tabs.transfers'))
                            ->key('transfers')
                            ->schema([
                                View::make('filament.resources.driver-resource.pages.driver-statement-transfers')->viewData($viewData),
                            ]),
                        Tab::make(__('admin.view_tabs.journeys'))
                            ->key('journeys')
                            ->schema([
                                View::make('filament.resources.driver-resource.pages.driver-statement-journeys')->viewData($viewData),
                            ]),
                        Tab::make(__('admin.view_tabs.history'))
                            ->key('history')
                            ->schema([
                                View::make('filament.resources.driver-resource.pages.driver-statement-history')->viewData($viewData),
                            ]),
                    ]),
            ]);
    }

    /**
     * Every month this driver has activity in, for the picker.
     *
     * @return array<string, string>
     */
    public function periodOptions(): array
    {
        $options = [];

        foreach (app(DriverStatementBuilder::class)->availablePeriods($this->driver()) as $period) {
            $options[$period['year'].'-'.$period['month']] = $period['label'];
        }

        return $options;
    }

    public function selectedPeriodKey(): string
    {
        return $this->year.'-'.$this->month;
    }

    public function selectPeriod(string $key): void
    {
        [$year, $month] = array_pad(explode('-', $key, 2), 2, null);

        $this->year = (int) $year;
        $this->month = (int) $month;
    }

    /** Formats an amount for the view, so no Blade template does arithmetic. */
    public function money(int|float|string|null $amount): string
    {
        return Money::formatWithCurrency($amount);
    }

    public function percentage(int|float|string|null $value): string
    {
        return $value === null ? '-' : Money::format($value).'%';
    }

    protected function getHeaderActions(): array
    {
        $statement = $this->statement()->statement;

        return [
            DriverSettlementActions::recordHandover($statement)->record($this->driver()),
            DriverSettlementActions::applyOffset($statement)->record($this->driver()),
            DriverSettlementActions::recordCommissionPayment($statement)->record($this->driver()),
            DriverSettlementActions::closeStatement($statement),
        ];
    }
}
