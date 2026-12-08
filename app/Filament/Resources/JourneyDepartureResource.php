<?php

namespace App\Filament\Resources;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Filament\Resources\JourneyDepartureResource\Actions\JourneyDepartureActions;
use App\Filament\Resources\JourneyDepartureResource\Pages\CreateJourneyDeparture as CreateJourneyDeparturePage;
use App\Filament\Resources\JourneyDepartureResource\Pages\ListJourneyDepartures;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Filament\Resources\JourneyDepartureResource\RelationManagers\BookingsRelationManager;
use App\Filament\Resources\JourneyDepartureResource\Schemas\DepartureWorkspaceSchema;
use App\Models\Journey;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDashboardFinancials;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Services\Journeys\JourneyOperationalQueries;
use App\Support\Journeys\JourneyBusinessDate;
use App\Support\Journeys\JourneyLabel;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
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

    protected static ?int $navigationSort = 3;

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
        return __('operations.navigation_journeys');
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
                        ->minDate(JourneyBusinessDate::today()->toDateString())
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
                    ->copyable()
                    ->limit(18)
                    ->tooltip(fn (JourneyDeparture $record): string => $record->reference),

                TextColumn::make('journey.slug')
                    ->label(__('admin.journey_departures.field_journey'))
                    // The title is what is read; the slug stays searchable
                    // underneath it, because an operator who has a URL in
                    // front of them should still be able to find the
                    // departure from it.
                    ->state(fn (JourneyDeparture $record): string => $record->journey === null
                        ? '-'
                        : JourneyLabel::for($record->journey))
                    ->tooltip(fn (JourneyDeparture $record): ?string => $record->journey?->slug)
                    ->searchable()
                    ->limit(24)
                    ->wrap(),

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
                    ->color(fn (JourneyDeparture $record): string => $record->isVehicleUndersized() ? 'danger' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('bookings_count')
                    ->label(__('admin.journey_departures.field_booking_count'))
                    ->state(fn (JourneyDeparture $record): int => $record->eligibleBookings()->count())
                    ->toggleable(isToggledHiddenByDefault: true),

                // Read from the list, because the audit's complaint was that
                // learning whether this week's departures had drivers meant
                // opening every one of them.
                TextColumn::make('driver.name')
                    ->label(__('admin.journey_departures.field_driver'))
                    ->placeholder('—')
                    ->searchable()
                    ->limit(20)
                    ->wrap(),

                TextColumn::make('readiness')
                    ->label(__('admin.journey_departures.readiness_heading'))
                    ->state(fn (JourneyDeparture $record): string => self::readinessLabel($record))
                    ->badge()
                    ->color(fn (JourneyDeparture $record): string => self::readinessColor($record)),

                TextColumn::make('tourGuide.name')
                    ->label(__('admin.journey_departures.field_tour_guide'))
                    ->state(fn (JourneyDeparture $record): string => $record->requiresGuideService()
                        ? ($record->tourGuide?->name ?? '—') : __('operations.not_applicable'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('unresolved_expense_count')
                    ->label(__('operations.unresolved_expenses'))
                    ->visible(fn (): bool => self::canReadFinancials())
                    ->state(fn (JourneyDeparture $record): ?int => self::canReadFinancials()
                        ? count(array_filter(app(JourneyDepartureWorkspace::class)->lines($record),
                            fn (array $line): bool => ! JourneyDepartureReconciliation::isResolved($line))) : null)
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('needs_review_at')
                    ->label(__('admin.journey_departures.field_needs_review'))
                    ->boolean()
                    ->trueIcon(Heroicon::OutlinedExclamationTriangle)
                    ->falseIcon(Heroicon::OutlinedCheck)
                    ->trueColor('danger')
                    ->falseColor('gray')
                    ->state(fn (JourneyDeparture $record): bool => $record->needsReview())
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('unpaid_guides')->label(__('operations.guide_payable'))
                    ->visible(fn (): bool => self::canReadFinancials())
                    ->query(fn (Builder $query): Builder => self::canReadFinancials()
                        ? $query->whereKey(app(JourneyDashboardFinancials::class)->guideObligations()['ids']) : $query),
                Filter::make('today')->label(__('operations.today_departures'))
                    ->query(fn (Builder $query): Builder => JourneyOperationalQueries::today($query)),
                Filter::make('preparation')->label(__('operations.preparation'))
                    ->query(fn (Builder $query): Builder => app(JourneyOperationalQueries::class)->needingPreparation($query)),
                Filter::make('unresolved_expenses')->label(__('operations.unresolved_expenses'))
                    ->visible(fn (): bool => self::canReadFinancials())
                    ->query(fn (Builder $query): Builder => self::canReadFinancials()
                        ? app(JourneyOperationalQueries::class)->unresolvedExpenses($query) : $query),
                Filter::make('reconciliation')->label(__('operations.reconciliation'))
                    ->visible(fn (): bool => self::canReadFinancials())
                    ->query(fn (Builder $query): Builder => self::canReadFinancials()
                        ? app(JourneyOperationalQueries::class)->unresolvedExpenses($query, true) : $query),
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
                    ->query(fn (Builder $query): Builder => JourneyOperationalQueries::upcoming($query)),
            ])
            ->recordActions([
                JourneyDepartureActions::assignBookings(),
            ])
            // The relations every row reads: the journey for its title, the
            // bookings for the party and the readiness, their children for a
            // per-child budgeted expense, the driver for the column above,
            // and the expenses the reconciliation is assembled from. Without
            // them a page of twenty departures is a query per departure per
            // question.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'journey', 'bookings', 'bookings.children', 'driver', 'tourGuide', 'expenses',
            ]));
    }

    /**
     * The detail page: one operational workspace, assembled in
     * DepartureWorkspaceSchema.
     *
     * Kept out of this class because it is long and because the sections are
     * the page's design rather than the resource's wiring: what is going
     * out, whether it can run, who is driving it, what it cost, what it
     * earns, and who is still owed.
     */
    public static function infolist(Schema $schema): Schema
    {
        return DepartureWorkspaceSchema::configure($schema);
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

    private static function canReadFinancials(): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials');
    }

    /**
     * Whether this departure can run, in one word, for the list.
     *
     * Derived through the memoised workspace, so a page of twenty rows asks
     * the readiness service twenty times rather than eighty.
     */
    public static function readinessLabel(JourneyDeparture $departure): string
    {
        $workspace = app(JourneyDepartureWorkspace::class);

        if (! $workspace->readinessApplies($departure)) {
            return __('admin.journey_departures.readiness_not_applicable');
        }

        return $workspace->isReady($departure)
            ? __('admin.journey_departures.readiness_ready')
            : __('admin.journey_departures.readiness_blocked', [
                'count' => count($workspace->gaps($departure)),
            ]);
    }

    public static function readinessColor(JourneyDeparture $departure): string
    {
        $workspace = app(JourneyDepartureWorkspace::class);

        if (! $workspace->readinessApplies($departure)) {
            return 'gray';
        }

        return $workspace->isReady($departure) ? 'success' : 'warning';
    }
}
