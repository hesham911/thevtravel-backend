<?php

namespace App\Filament\Resources;

use App\DTOs\Journeys\JourneyDepartureEconomics;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Filament\Resources\JourneyDepartureResource\Actions\JourneyDepartureActions;
use App\Filament\Resources\JourneyDepartureResource\Pages\CreateJourneyDeparture as CreateJourneyDeparturePage;
use App\Filament\Resources\JourneyDepartureResource\Pages\ListJourneyDepartures;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Filament\Resources\JourneyDepartureResource\RelationManagers\BookingsRelationManager;
use App\Models\Journey;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Operational departures: which van leaves on which morning, and whose
 * bookings are on it.
 *
 * Why this screen exists. Two Group bookings of four travelling on the same
 * day can share one microbus and one guide — that is what the customers
 * agreed to when they chose Group. Without a departure the operation would
 * pay for two vans and two guides on paper and read a loss that never
 * happened. This screen is where somebody decides which parties travel
 * together, and sees what that decision does to the margin.
 *
 * It is operational, not financial authority. Nothing here writes a
 * customer's price, discount or booking status. The revenue column is READ
 * from each booking's own immutable snapshot, which is why merging and
 * un-merging are safe to do and why a merge can never surprise a customer.
 *
 * Estimated and realised costs are shown side by side and never merged. The
 * estimate comes from the journey's configured costs at today's exchange
 * rate; the realised figures are typed in afterwards. A departure with
 * nothing recorded shows no realised total at all rather than a zero, which
 * would read as a free morning.
 *
 * Read-mostly, like the booking screen. Every change goes through the
 * actions in App\Actions\Journeys, each behind its own permission and each
 * leaving a trail, so the detail page is an infolist with buttons rather
 * than an editable form. The one form creates an empty departure.
 */
class JourneyDepartureResource extends Resource
{
    protected static ?string $model = JourneyDeparture::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    // Between the bookings screen and the pricing settings: an operator
    // reads a booking, then decides which van it goes on.
    protected static ?int $navigationSort = 5;

    public static function getNavigationLabel(): string
    {
        return __('admin.journey_departures.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.journey_departures.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.journey_departures.plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        // Declared explicitly, and matching the group the panel registers:
        // an undeclared group ties with the first one and lands wherever
        // discovery order happens to put it.
        return __('admin.journey_bookings.navigation_group');
    }

    /**
     * The count of departures still needing a person to look at them — a
     * cancelled booking on board, or a party that outgrew its van.
     */
    public static function getNavigationBadge(): ?string
    {
        $count = JourneyDeparture::query()
            ->active()
            ->whereNotNull('needs_review_at')
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    /**
     * Creating a departure asks for the two facts that define it and nothing
     * else. The vehicle is not chosen here: it follows from the bookings put
     * on it, and a departure that picked its van before it knew its
     * passengers would be choosing twice.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('admin.journey_departures.section_departure'))
                ->columns(2)
                ->schema([
                    Select::make('journey_id')
                        ->label(__('admin.journey_departures.field_journey'))
                        ->options(fn (): array => Journey::query()
                            ->published()
                            ->orderBy('slug')
                            ->pluck('slug', 'id')
                            ->all())
                        ->searchable()
                        ->required(),

                    DatePicker::make('departure_date')
                        ->label(__('admin.journey_departures.field_departure_date'))
                        ->native(false)
                        ->minDate(now()->startOfDay())
                        ->required(),

                    Textarea::make('notes')
                        ->label(__('admin.journey_departures.field_notes'))
                        ->rows(3)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('departure_date')
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.journey_departures.field_reference'))
                    ->searchable()
                    ->copyable(),

                TextColumn::make('journey.slug')
                    ->label(__('admin.journey_departures.field_journey'))
                    ->searchable()
                    ->limit(30),

                TextColumn::make('departure_date')
                    ->label(__('admin.journey_departures.field_departure_date'))
                    ->date()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('admin.journey_departures.field_status'))
                    ->badge()
                    ->formatStateUsing(fn (JourneyDepartureStatus $state): string => $state->label())
                    ->color(fn (JourneyDepartureStatus $state): string => $state->color()),

                // Computed from the bookings on board, so it cannot drift
                // from them. Not sortable for the same reason: there is no
                // column to sort on, and a stored counter would be a second
                // source of truth.
                TextColumn::make('passengers')
                    ->label(__('admin.journey_departures.field_passenger_count'))
                    ->state(fn (JourneyDeparture $record): string => $record->passengerCount()
                        .($record->vehicleCapacity() === null ? '' : ' / '.$record->vehicleCapacity())),

                TextColumn::make('vehicle')
                    ->label(__('admin.journey_departures.field_vehicle_category'))
                    ->state(fn (JourneyDeparture $record): string => $record->operationalVehicle()?->label() ?? '—')
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => $record->isVehicleUndersized() ? 'danger' : 'gray'),

                TextColumn::make('bookings_count')
                    ->label(__('admin.journey_departures.field_booking_count'))
                    ->counts('bookings'),

                IconColumn::make('needs_review_at')
                    ->label(__('admin.journey_departures.field_needs_review'))
                    ->boolean()
                    ->trueIcon(Heroicon::OutlinedExclamationTriangle)
                    ->falseIcon(Heroicon::OutlinedCheck)
                    ->trueColor('danger')
                    ->falseColor('gray')
                    ->state(fn (JourneyDeparture $record): bool => $record->needsReview()),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.journey_departures.field_status'))
                    ->options(JourneyDepartureStatus::options()),

                SelectFilter::make('journey_id')
                    ->label(__('admin.journey_departures.field_journey'))
                    ->relationship('journey', 'slug')
                    ->searchable(),

                TernaryFilter::make('needs_review_at')
                    ->label(__('admin.journey_departures.field_needs_review'))
                    ->nullable(),

                Filter::make('upcoming')
                    ->label(__('admin.journey_departures.filter_upcoming'))
                    ->query(fn (Builder $query): Builder => $query
                        ->whereDate('departure_date', '>=', now()->toDateString())),
            ])
            ->recordActions([
                JourneyDepartureActions::assignBooking(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['journey', 'bookings']));
    }

    /**
     * The detail page: what is going out, what it is expected to cost, what
     * it earns, and what was really paid.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make(__('admin.journey_departures.section_departure'))
                ->columns(3)
                ->schema([
                    TextEntry::make('reference')->label(__('admin.journey_departures.field_reference'))->copyable(),
                    TextEntry::make('journey.slug')->label(__('admin.journey_departures.field_journey')),
                    TextEntry::make('departure_date')->label(__('admin.journey_departures.field_departure_date'))->date(),
                    TextEntry::make('status')
                        ->label(__('admin.journey_departures.field_status'))
                        ->badge()
                        ->formatStateUsing(fn (JourneyDepartureStatus $state): string => $state->label())
                        ->color(fn (JourneyDepartureStatus $state): string => $state->color()),
                    TextEntry::make('review_reason')
                        ->label(__('admin.journey_departures.field_review_reason'))
                        ->color('danger')
                        ->visible(fn (JourneyDeparture $record): bool => $record->needsReview())
                        ->columnSpan(2),
                    TextEntry::make('notes')
                        ->label(__('admin.journey_departures.field_notes'))
                        ->placeholder('—')
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.journey_departures.section_vehicle'))
                ->columns(4)
                ->schema([
                    TextEntry::make('passenger_count')
                        ->label(__('admin.journey_departures.field_passenger_count'))
                        ->state(fn (JourneyDeparture $record): int => $record->passengerCount()),
                    TextEntry::make('vehicle_required')
                        ->label(__('admin.journey_departures.field_vehicle_required'))
                        ->state(fn (JourneyDeparture $record): string => $record->requiredVehicle()?->label() ?? '—'),
                    TextEntry::make('vehicle_recorded')
                        ->label(__('admin.journey_departures.field_vehicle_category'))
                        ->state(fn (JourneyDeparture $record): string => $record->operationalVehicle()?->label() ?? '—')
                        ->badge()
                        ->color(fn (JourneyDeparture $record): string => $record->isVehicleUndersized() ? 'danger' : 'gray'),
                    TextEntry::make('vehicle_capacity')
                        ->label(__('admin.journey_departures.field_vehicle_capacity'))
                        ->state(fn (JourneyDeparture $record): string => (string) ($record->vehicleCapacity() ?? '—')),
                    TextEntry::make('vehicle_warning')
                        ->hiddenLabel()
                        ->color('danger')
                        ->state(fn (JourneyDeparture $record): string => __('admin.journey_departures.vehicle_undersized_warning', [
                            'capacity' => (int) $record->vehicle_category?->maxCapacity(),
                            'passengers' => $record->passengerCount(),
                        ]))
                        ->visible(fn (JourneyDeparture $record): bool => $record->isVehicleUndersized())
                        ->columnSpanFull(),
                ]),

            // Gated on the booking module's own financial permission, not on
            // being able to see a departure: an operator who arranges vans
            // has no business reading what the company earns on them.
            Section::make(__('admin.journey_departures.section_economics'))
                ->columns(3)
                ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'))
                ->schema([
                    TextEntry::make('revenue')
                        ->label(__('admin.journey_departures.revenue_usd'))
                        ->helperText(__('admin.journey_departures.revenue_notice'))
                        ->state(fn (JourneyDeparture $record): string => Money::formatWithCurrency(
                            self::economics($record)->revenueUsd
                        )),

                    TextEntry::make('estimated_cost_egp')
                        ->label(__('admin.journey_departures.estimated_cost_egp'))
                        ->helperText(__('admin.journey_departures.cost_estimate_notice'))
                        ->state(function (JourneyDeparture $record): string {
                            $cost = self::economics($record)->estimatedCostEgp;

                            return $cost === null
                                ? __('admin.journey_departures.cost_not_estimable')
                                : Egp::formatWithCurrency($cost);
                        }),

                    TextEntry::make('estimated_cost_usd')
                        ->label(__('admin.journey_departures.estimated_cost_usd'))
                        ->state(function (JourneyDeparture $record): string {
                            $cost = self::economics($record)->estimatedCostUsd;

                            return $cost === null
                                ? __('admin.journey_departures.cost_not_estimable')
                                : Money::formatWithCurrency($cost);
                        }),

                    TextEntry::make('estimated_profit')
                        ->label(__('admin.journey_departures.profit_usd'))
                        ->state(function (JourneyDeparture $record): string {
                            $profit = self::economics($record)->estimatedProfitUsd();

                            return $profit === null
                                ? __('admin.journey_departures.cost_not_estimable')
                                : Money::formatWithCurrency($profit);
                        })
                        ->color(fn (JourneyDeparture $record): string => self::economics($record)->isLossMaking()
                            ? 'danger'
                            : 'success')
                        ->weight('bold'),

                    TextEntry::make('loss_warning')
                        ->hiddenLabel()
                        ->color('danger')
                        ->state(fn (): string => __('admin.journey_departures.loss_warning'))
                        ->visible(fn (JourneyDeparture $record): bool => self::economics($record)->isLossMaking())
                        ->columnSpan(2),

                    TextEntry::make('legacy_revenue_note')
                        ->hiddenLabel()
                        ->color('warning')
                        ->state(fn (JourneyDeparture $record): string => __('admin.journey_departures.legacy_revenue_note', [
                            'count' => self::economics($record)->legacyPricedBookingCount,
                        ]))
                        ->visible(fn (JourneyDeparture $record): bool => self::economics($record)->hasLegacyPricedBookings())
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.journey_departures.section_actual_costs'))
                ->description(__('admin.journey_departures.section_actual_costs_description'))
                ->columns(3)
                ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'))
                ->schema([
                    TextEntry::make('actual_vehicle_cost_egp')
                        ->label(__('admin.journey_departures.field_actual_vehicle_cost_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('actual_guide_cost_egp')
                        ->label(__('admin.journey_departures.field_actual_guide_cost_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('actual_permit_cost_egp')
                        ->label(__('admin.journey_departures.field_actual_permit_cost_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('actual_meal_cost_egp')
                        ->label(__('admin.journey_departures.field_actual_meal_cost_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('actual_extra_cost_egp')->label(__('journey_setup.actual_extra_cost'))->placeholder('—')->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('actual_total')
                        ->label(__('admin.journey_departures.actual_cost_egp'))
                        ->state(fn (JourneyDeparture $record): string => $record->actualCostEgp() === null
                            ? '—'
                            : Egp::formatWithCurrency($record->actualCostEgp()))
                        ->weight('bold'),
                    TextEntry::make('actual_egp_per_usd')
                        ->label(__('admin.journey_departures.actual_fx_rate'))
                        ->placeholder(fn (JourneyDeparture $record): string => $record->hasActualCosts()
                            ? __('admin.journey_departures.actual_fx_reconciliation') : '—'),
                    TextEntry::make('actual_usd')
                        ->label(__('admin.journey_departures.actual_cost_usd'))
                        ->state(fn (JourneyDeparture $record): string => self::economics($record)->actualCostUsd === null
                            ? '—' : Money::formatWithCurrency(self::economics($record)->actualCostUsd)),
                    TextEntry::make('actual_profit')
                        ->label(__('admin.journey_departures.profit_on_actual_usd'))
                        ->state(function (JourneyDeparture $record): string {
                            $profit = self::economics($record)->actualProfitUsd();

                            return $profit === null ? '—' : Money::formatWithCurrency($profit);
                        }),
                    TextEntry::make('actual_cost_notes')
                        ->label(__('admin.journey_departures.field_actual_cost_notes'))
                        ->placeholder('—')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [
            BookingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJourneyDepartures::route('/'),
            'create' => CreateJourneyDeparturePage::route('/create'),
            'view' => ViewJourneyDeparture::route('/{record}'),
        ];
    }

    private static function economics(JourneyDeparture $departure): JourneyDepartureEconomics
    {
        return app(JourneyDepartureCosting::class)->for($departure);
    }
}
