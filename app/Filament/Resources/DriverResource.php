<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DriverResource\Pages\CreateDriver;
use App\Filament\Resources\DriverResource\Pages\DriverMonthlyStatements;
use App\Filament\Resources\DriverResource\Pages\EditDriver;
use App\Filament\Resources\DriverResource\Pages\ListDrivers;
use App\Filament\Resources\DriverResource\Pages\ViewDriver;
use App\Filament\Resources\DriverResource\RelationManagers\CashHandoversRelationManager;
use App\Filament\Resources\DriverResource\RelationManagers\CollectionRefundsRelationManager;
use App\Filament\Resources\DriverResource\RelationManagers\CustomerCollectionsRelationManager;
use App\Filament\Resources\DriverResource\RelationManagers\PreviousBookingsRelationManager;
use App\Filament\Resources\DriverResource\RelationManagers\SettlementEntriesRelationManager;
use App\Filament\Resources\DriverResource\RelationManagers\UpcomingBookingsRelationManager;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Services\Journeys\JourneyDashboardFinancials;
use App\Services\Transportation\DriverLedger;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * The driver roster.
 *
 * A driver and their car are one form because they are one thing in this
 * operation: the same person always arrives in the same vehicle. There is no
 * Vehicles resource and no vehicle relationship to manage.
 *
 * Drivers have no accounts. Nothing here creates a login, sends an
 * invitation or exposes a driver-facing screen — `is_active` is the only
 * switch that affects dispatch, and it affects it by making the driver
 * unavailable for new assignments while leaving every trip they have
 * already run exactly as it was.
 *
 * Bulk deletion is deliberately absent from the table: whether a driver may
 * be deleted depends on that driver's own booking history (see
 * DriverPolicy::delete), which one answer for a whole selection cannot
 * express.
 */
class DriverResource extends Resource
{
    protected static ?string $model = Driver::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationLabel(): string
    {
        return __('admin.transportation.drivers_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.transportation.drivers_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.transportation.drivers_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('operations.navigation_providers');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('admin.transportation.section_driver'))
                // Three columns rather than two: the three contact fields
                // then fill one row instead of leaving half of a second one
                // blank.
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    TextInput::make('name')
                        ->label(__('admin.transportation.field_name'))
                        ->required()
                        ->maxLength(255),
                    TextInput::make('phone_number')
                        ->label(__('admin.transportation.field_phone_number'))
                        ->tel()
                        ->required()
                        ->maxLength(32),
                    TextInput::make('whatsapp_number')
                        ->label(__('admin.transportation.field_whatsapp_number'))
                        ->tel()
                        ->maxLength(32),
                ]),

            Section::make(__('admin.transportation.section_vehicle'))
                ->description(__('admin.transportation.field_vehicle'))
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                ->schema([
                    TextInput::make('car_type')
                        ->label(__('admin.transportation.field_car_type'))
                        ->required()
                        ->maxLength(100),
                    TextInput::make('car_make_model')
                        ->label(__('admin.transportation.field_car_make_model'))
                        ->required()
                        ->maxLength(150),
                    TextInput::make('license_plate')
                        ->label(__('admin.transportation.field_license_plate'))
                        ->required()
                        ->maxLength(32),
                    TextInput::make('passenger_capacity')
                        ->label(__('admin.transportation.field_passenger_capacity'))
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->maxValue(60),
                    TextInput::make('luggage_capacity')
                        ->label(__('admin.transportation.field_luggage_capacity'))
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(60),
                ]),

            Section::make(__('admin.transportation.section_internal'))
                ->schema([
                    Toggle::make('is_active')
                        ->label(__('admin.transportation.field_is_active'))
                        ->default(true),
                    Textarea::make('internal_notes')
                        ->label(__('admin.transportation.field_internal_notes'))
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->extraAttributes(['class' => 'thevtravel-details'])
            ->components([
                Section::make(__('admin.transportation.section_driver'))
                    ->columns(['sm' => 2, 'xl' => 3])
                    ->schema([
                        TextEntry::make('name')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_name')),
                        IconEntry::make('is_active')
                            ->label(__('admin.transportation.field_is_active'))
                            ->boolean(),
                        TextEntry::make('phone_number')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_phone_number')),
                        TextEntry::make('whatsapp_number')->extraAttributes(['dir' => 'auto'])
                            ->label(__('admin.transportation.field_whatsapp_number'))
                            ->placeholder('-'),
                    ]),

                Section::make(__('admin.transportation.section_vehicle'))
                    ->columns(['sm' => 2, 'xl' => 3])
                    ->schema([
                        TextEntry::make('car_type')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_car_type')),
                        TextEntry::make('car_make_model')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_car_make_model')),
                        TextEntry::make('license_plate')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_license_plate')),
                        TextEntry::make('passenger_capacity')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_passenger_capacity')),
                        TextEntry::make('luggage_capacity')->extraAttributes(['dir' => 'auto'])
                            ->label(__('admin.transportation.field_luggage_capacity'))
                            ->placeholder('-'),
                    ]),

                // The driver's account at a glance. Visible only to someone who
                // may read the books, which is a different permission from
                // reading the roster — a dispatcher has no business seeing what
                // a driver is owed.
                Section::make(__('admin.transportation_finance.section_financial_summary'))
                    ->description(__('operations.driver_usd_scope'))
                    ->columns(['sm' => 2, 'xl' => 3])
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->can('viewAny', DriverMonthlyStatement::class))
                    ->schema([
                        TextEntry::make('company_receivable')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('admin.transportation_finance.field_company_receivable'))
                            ->helperText(__('admin.transportation_finance.company_receivable_helper'))
                            ->state(fn (Driver $record): string => Money::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->companyReceivable
                            )),
                        TextEntry::make('driver_payable')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('admin.transportation_finance.field_driver_payable'))
                            ->helperText(__('admin.transportation_finance.driver_payable_helper'))
                            ->state(fn (Driver $record): string => Money::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->driverPayable
                            )),
                        // The net keeps its sign, and the sign is spelled out in
                        // words: a bare negative number is read wrongly often
                        // enough to be worth a sentence.
                        TextEntry::make('net_settlement')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('admin.transportation_finance.field_net_settlement'))
                            ->state(fn (Driver $record): string => Money::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->netSettlement()
                            ))
                            ->helperText(function (Driver $record): string {
                                $balances = app(JourneyDashboardFinancials::class)->driverBalances($record);

                                return match (true) {
                                    $balances->driverOwesCompany() => __('admin.transportation_finance.net_direction_driver_owes_company'),
                                    $balances->companyOwesDriver() => __('admin.transportation_finance.net_direction_company_owes_driver'),
                                    default => __('admin.transportation_finance.net_direction_balanced'),
                                };
                            }),
                        TextEntry::make('total_collections')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('admin.transportation_finance.field_total_collections'))
                            ->state(fn (Driver $record): string => Money::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->components['collections']
                            )),
                        TextEntry::make('total_handovers')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('admin.transportation_finance.field_total_handovers'))
                            ->state(fn (Driver $record): string => Money::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->components['handovers']
                            )),
                        TextEntry::make('paid_transfer_commissions')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('operations.paid_transfer_commissions'))
                            ->state(fn (Driver $record): string => Money::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->components['commission_payments']
                            )),
                        TextEntry::make('total_commissions')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('admin.transportation_finance.field_total_commissions'))
                            ->state(fn (Driver $record): string => Money::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->components['commissions']
                            )),
                    ]),

                Section::make(__('operations.journey_transportation_egp'))
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->can('viewAny', DriverMonthlyStatement::class))
                    ->columns(['sm' => 3])
                    ->schema([
                        TextEntry::make('journey_earned')->label(__('operations.earned'))
                            ->extraAttributes(['dir' => 'ltr'])
                            ->state(fn (Driver $record): string => Egp::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->components['journey_transportation_earned_egp'])),
                        TextEntry::make('journey_paid')->label(__('operations.paid'))
                            ->extraAttributes(['dir' => 'ltr'])
                            ->state(fn (Driver $record): string => Egp::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->components['journey_transportation_paid_egp'])),
                        TextEntry::make('journey_payable')->label(__('operations.outstanding'))
                            ->extraAttributes(['dir' => 'ltr'])
                            ->helperText(__('operations.earned_only'))
                            ->state(fn (Driver $record): string => Egp::formatWithCurrency(
                                app(JourneyDashboardFinancials::class)->driverBalances($record)->journeyTransportationPayableEgp)),
                    ]),

                Section::make(__('admin.transportation.section_internal'))
                    ->schema([
                        TextEntry::make('internal_notes')->extraAttributes(['dir' => 'auto'])
                            ->label(__('admin.transportation.field_internal_notes'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.transportation.field_name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('phone_number')
                    ->label(__('admin.transportation.field_phone_number'))
                    ->searchable(),
                TextColumn::make('car_make_model')
                    ->label(__('admin.transportation.field_car_make_model'))
                    ->searchable()
                    ->description(fn (Driver $record): string => $record->car_type),
                TextColumn::make('license_plate')
                    ->label(__('admin.transportation.field_license_plate'))
                    ->searchable(),
                TextColumn::make('passenger_capacity')
                    ->label(__('admin.transportation.field_passenger_capacity'))
                    ->sortable(),
                TextColumn::make('upcoming_bookings_count')
                    ->label(__('admin.transportation.field_upcoming_bookings'))
                    ->counts('upcomingBookings'),
                TextColumn::make('net_settlement')
                    ->label(__('admin.transportation_finance.field_net_settlement'))
                    ->state(fn (Driver $record): string => Money::formatWithCurrency(
                        self::ledger()->balances($record)->netSettlement()
                    ))
                    // Not sortable: it is derived from the ledger per row and
                    // there is no column for the database to order by.
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->can('viewAny', DriverMonthlyStatement::class))
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label(__('admin.transportation.field_is_active'))
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('admin.transportation.filter_active')),
                SelectFilter::make('car_type')
                    ->label(__('admin.transportation.field_car_type'))
                    ->options(fn (): array => Driver::query()
                        ->distinct()
                        ->orderBy('car_type')
                        ->pluck('car_type', 'car_type')
                        ->all()),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                self::statementsAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    RestoreBulkAction::make(),
                ]),
            ])
            // Newest driver first, so a roster someone has just been
            // added to opens on them. The name column stays sortable for
            // looking one up alphabetically.
            ->defaultSort('created_at', 'desc');
    }

    /**
     * The trip lists first, then the financial history. Each financial
     * manager is gated by its own policy (RelationManager::canViewForRecord
     * checks `viewAny` on the related model), so the books do not open to
     * someone whose job is the roster.
     */
    public static function getRelations(): array
    {
        return [
            UpcomingBookingsRelationManager::class,
            PreviousBookingsRelationManager::class,
            CustomerCollectionsRelationManager::class,
            CashHandoversRelationManager::class,
            SettlementEntriesRelationManager::class,
            CollectionRefundsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDrivers::route('/'),
            'create' => CreateDriver::route('/create'),
            'view' => ViewDriver::route('/{record}'),
            'edit' => EditDriver::route('/{record}/edit'),
            // A statement is always a question about one driver, so it is a
            // page under the driver rather than a top-level navigation item.
            'statements' => DriverMonthlyStatements::route('/{record}/statements'),
        ];
    }

    /**
     * The link through to a driver's monthly statements, shared by the table
     * row and the detail page's header so the two cannot disagree about who
     * may see it.
     */
    public static function statementsAction(): Action
    {
        return Action::make('monthlyStatements')
            ->label(__('admin.transportation_finance.action_open_statements'))
            ->icon(Heroicon::OutlinedDocumentCurrencyDollar)
            ->color('gray')
            ->url(fn (Driver $record): string => static::getUrl('statements', ['record' => $record]))
            ->visible(fn (Driver $record): bool => DriverMonthlyStatements::canView($record));
    }

    /**
     * Resolved per call rather than held on the resource: the balances shown
     * must reflect the ledger at render time, and a resource is a long-lived
     * static.
     */
    private static function ledger(): DriverLedger
    {
        return app(DriverLedger::class);
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
