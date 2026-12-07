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
use App\Services\Journeys\JourneyDepartureReadiness;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Support\Journeys\JourneyLabel;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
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
                        // By title, not by slug: see JourneyLabel.
                        ->options(fn (): array => JourneyLabel::options())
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
                    // The title is what is read; the slug stays searchable
                    // underneath it, because an operator who has a URL in
                    // front of them should still be able to find the
                    // departure from it.
                    ->state(fn (JourneyDeparture $record): string => $record->journey === null
                        ? '-'
                        : JourneyLabel::for($record->journey))
                    ->description(fn (JourneyDeparture $record): ?string => $record->journey?->slug)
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
                    // Every journey, not only the published ones: a
                    // departure of a journey since unpublished still has to
                    // be findable.
                    ->options(fn (): array => JourneyLabel::options(Journey::query()))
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
                    TextEntry::make('journey.slug')->label(__('admin.journey_departures.field_journey'))
                        ->state(fn (JourneyDeparture $record): ?string => $record->journey === null ? null : JourneyLabel::withSlug($record->journey))
                        ->placeholder('-'),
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

            // Asked before the morning, not discovered at completion. A
            // departure with no driver, no agreed fee or an unconfirmed
            // booking on board used to look perfectly fine until somebody
            // tried to close it, by which time the van should have left.
            //
            // Deliberately NOT the expense reconciliation: an expense
            // nobody can know yet must not hold up preparing a departure.
            Section::make(__('admin.journey_departures.readiness_heading'))
                ->columns(1)
                ->visible(fn (JourneyDeparture $record): bool => app(JourneyDepartureReadiness::class)->applies($record))
                ->schema([
                    TextEntry::make('readiness')
                        ->hiddenLabel()
                        ->state(fn (JourneyDeparture $record): array|string => self::readiness($record) === []
                            ? __('admin.journey_departures.readiness_ready')
                            : self::readiness($record))
                        ->badge()
                        ->color(fn (JourneyDeparture $record): string => self::readiness($record) === [] ? 'success' : 'warning')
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
                            $cost = self::economics($record)->estimatedCostUsd();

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

                    TextEntry::make('estimate_frozen_hint')
                        ->label(__('admin.journey_departures.estimate_frozen_label'))
                        ->hiddenLabel()
                        ->color('gray')
                        ->state(fn (): string => __('admin.journey_departures.estimate_frozen_hint'))
                        ->visible(fn (JourneyDeparture $record): bool => $record->hasFrozenEstimate())
                        ->columnSpanFull(),

                    TextEntry::make('legacy_revenue_note')
                        ->hiddenLabel()
                        ->color('warning')
                        ->state(fn (JourneyDeparture $record): string => __('admin.journey_departures.legacy_revenue_note', [
                            'count' => self::economics($record)->legacyPricedBookingCount,
                        ]))
                        ->visible(fn (JourneyDeparture $record): bool => self::economics($record)->hasLegacyPricedBookings())
                        ->columnSpanFull(),
                ]),

            // The operation's own obligations: ONE combined transportation
            // fee covering the vehicle and the driver, and ONE guide fee,
            // whatever number of bookings travel. Both in EGP, because both
            // are agreed and settled in pounds.
            //
            // Shown apart from the recorded expenses because they are a
            // different kind of fact — an agreement, not a receipt — and
            // apart from the estimate because an estimate is a pricing
            // input. There is deliberately no vehicle cost field anywhere:
            // the vehicle is inside the transportation fee, and a second
            // place to record it is how the same money gets subtracted
            // twice.
            Section::make(__('admin.journey_departures.operational_obligations'))
                ->description(__('admin.journey_departures.fees_once_hint'))
                ->columns(3)
                ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'))
                ->schema([
                    TextEntry::make('driver.name')
                        ->label(__('admin.journey_departures.field_driver'))
                        ->placeholder('—'),
                    TextEntry::make('agreed_transportation_fee_egp')
                        ->label(__('admin.journey_departures.field_agreed_transportation_fee_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('transportation_fee_earned_egp')
                        ->label(__('admin.journey_departures.field_transportation_fee_earned_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('transportation_fee_paid_egp')
                        ->label(__('admin.journey_departures.field_transportation_fee_paid_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('tourGuide.name')
                        ->label(__('admin.journey_departures.field_tour_guide'))
                        ->placeholder('—'),
                    TextEntry::make('agreed_guide_fee_egp')
                        ->label(__('admin.journey_departures.field_agreed_guide_fee_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('tour_guide_paid_egp')
                        ->label(__('admin.journey_departures.field_tour_guide_paid_egp'))
                        ->placeholder('—')
                        ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                    TextEntry::make('obligations_total')
                        ->label(__('admin.journey_departures.operational_obligations'))
                        // A dash, not a total, while either fee is unagreed:
                        // adding an unagreed fee in as zero would read as
                        // "this crew costs nothing".
                        ->state(function (JourneyDeparture $record): ?string {
                            $obligations = self::economics($record)->obligationsEgp();

                            return $obligations === null ? null : Egp::formatWithCurrency($obligations);
                        })
                        ->placeholder('—')
                        ->weight('bold'),
                    TextEntry::make('bookings_covered')
                        ->label(__('admin.journey_departures.bookings_covered'))
                        ->state(fn (JourneyDeparture $record): int => $record->eligibleBookings()->count()),
                ]),

            Section::make(__('admin.journey_departures.section_actual_costs'))
                ->description(__('admin.journey_departures.section_actual_costs_description'))
                ->columns(3)
                ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials'))
                ->schema([
                    // ONE list, assembled from the journey's budget and the
                    // bookings on board — not a list of what somebody
                    // happened to enter. Every expense this departure
                    // incurs appears whether or not it has been touched, so
                    // an expense nobody remembered is a visible gap rather
                    // than an absence that quietly flatters the margin.
                    //
                    // Each row names the one record that owns its amount.
                    // The transportation fee and the guide's fee are read
                    // from the agreements that created them and are not
                    // enterable here; everything else is an expense row.
                    RepeatableEntry::make('reconciliation')
                        // F21. ->hiddenLabel() hides the label from sight
                        // but Filament still emits it for assistive
                        // technology, so an untranslated one is read out in
                        // English on an Arabic page — and a field NAME is
                        // read out when there is no label at all. The three
                        // entries the audit found this way are given real
                        // translated labels here, and stay visually hidden.
                        ->label(__('admin.journey_departures.section_reconciliation'))
                        ->hiddenLabel()
                        ->state(fn (JourneyDeparture $record): array => self::reconciliation($record))
                        ->columns(5)
                        ->columnSpanFull()
                        ->schema([
                            TextEntry::make('label')
                                ->label(__('admin.journey_departure_expenses.field_label')),
                            TextEntry::make('estimated_egp')
                                ->label(__('admin.journey_departures.reconciliation_estimated'))
                                // A dash for no budget at all, which is not
                                // a budget of nothing.
                                ->placeholder('—')
                                ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                            TextEntry::make('actual_egp')
                                ->label(__('admin.journey_departures.reconciliation_actual'))
                                ->placeholder('—')
                                ->formatStateUsing(fn (?string $state): string => Egp::formatWithCurrency($state)),
                            TextEntry::make('variance_egp')
                                ->label(__('admin.journey_departures.reconciliation_variance'))
                                ->placeholder('—')
                                // Signed: under budget is the usual case
                                // and reads as a negative here.
                                ->formatStateUsing(fn (?string $state): string => $state === null
                                    ? '—'
                                    : (bccomp($state, '0', 2) > 0 ? '+' : '').$state.' '.Egp::CURRENCY)
                                ->color(fn (?string $state): string => $state !== null && bccomp($state, '0', 2) > 0
                                    ? 'danger'
                                    : 'gray'),
                            TextEntry::make('state')
                                ->label(__('admin.journey_departures.reconciliation_state'))
                                ->badge()
                                ->formatStateUsing(fn (string $state): string => __('admin.journey_departures.reconciliation_state_'.$state))
                                ->color(fn (string $state): string => match ($state) {
                                    JourneyDepartureReconciliation::INCURRED => 'success',
                                    JourneyDepartureReconciliation::CONFIRMED_ZERO => 'success',
                                    JourneyDepartureReconciliation::NOT_INCURRED => 'gray',
                                    default => 'warning',
                                }),
                        ]),
                    // Said plainly, because the figures below it are not a
                    // final result while anything above is unanswered.
                    TextEntry::make('actuals_incomplete')
                        ->label(__('admin.journey_departures.actuals_incomplete_label'))
                        ->hiddenLabel()
                        ->color('warning')
                        ->state(__('admin.journey_departures.reconciliation_incomplete'))
                        ->visible(fn (JourneyDeparture $record): bool => ! app(JourneyDepartureReconciliation::class)->isComplete($record))
                        ->columnSpanFull(),
                    TextEntry::make('actual_expenses_total')
                        ->label(__('admin.journey_departures.actual_cost_egp'))
                        ->state(fn (JourneyDeparture $record): string => $record->actualExpensesEgp() === null
                            ? '—'
                            : Egp::formatWithCurrency($record->actualExpensesEgp()))
                        ->weight('bold'),
                    TextEntry::make('reporting_egp_per_usd')
                        ->label(__('admin.journey_departures.actual_fx_rate'))
                        ->placeholder(fn (JourneyDeparture $record): string => $record->hasActualExpenses()
                            ? __('admin.journey_departures.actual_fx_reconciliation') : '—'),
                    TextEntry::make('actual_usd')
                        ->label(__('admin.journey_departures.actual_cost_usd'))
                        ->state(fn (JourneyDeparture $record): string => self::economics($record)->actualCostUsd() === null
                            ? '—' : Money::formatWithCurrency(self::economics($record)->actualCostUsd())),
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

    /**
     * Every expense this departure incurs, estimated beside actual.
     *
     * @return list<array<string, mixed>>
     */
    private static function reconciliation(JourneyDeparture $departure): array
    {
        return app(JourneyDepartureReconciliation::class)->lines($departure);
    }

    /**
     * What stands between this departure and running, in words.
     *
     * @return list<string>
     */
    private static function readiness(JourneyDeparture $departure): array
    {
        return app(JourneyDepartureReadiness::class)->gaps($departure);
    }
}
