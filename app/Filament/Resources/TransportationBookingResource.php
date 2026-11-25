<?php

namespace App\Filament\Resources;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Enums\Transportation\TripType;
use App\Filament\Resources\TransportationBookingResource\Actions\TransportationBookingActions;
use App\Filament\Resources\TransportationBookingResource\Actions\TransportationCollectionActions;
use App\Filament\Resources\TransportationBookingResource\Pages\ListTransportationBookings;
use App\Filament\Resources\TransportationBookingResource\Pages\ViewTransportationBooking;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use App\Support\Transportation\Money;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Transfer bookings — the dispatcher's queue.
 *
 * Read-only plus actions, deliberately. There is no create page (bookings
 * arrive through the public endpoint) and no edit form (every change that
 * matters is a lifecycle move with its own rules, its own permission and its
 * own entry in the trail). The one free-text field staff own, the
 * administrative note, has its own small action.
 *
 * That is also how "completed bookings are read-only for operational
 * fields" is enforced: there is no form through which the trip, the price or
 * the driver could be edited at all, and every action that would change them
 * is hidden and refused once the booking is completed or cancelled.
 *
 * The confirmed price is labelled as an agreed fare throughout and never as
 * a payment. Nothing on this screen says a completed trip has been paid for.
 *
 * @see TransportationBookingActions for the lifecycle buttons
 */
class TransportationBookingResource extends Resource
{
    protected static ?string $model = TransportationBooking::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function getNavigationLabel(): string
    {
        return __('admin.transportation.bookings_navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.transportation.bookings_model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.transportation.bookings_plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.transportation.navigation_group');
    }

    /** Pending requests are what the dispatcher is meant to act on first. */
    public static function getNavigationBadge(): ?string
    {
        $pending = static::getModel()::query()
            ->where('status', TransportationBookingStatus::Pending->value)
            ->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * No form: this resource has no create or edit page. Filament still asks
     * a resource for its form schema in some contexts, so an empty schema is
     * returned rather than leaving the method off.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->extraAttributes(['class' => 'thevtravel-details'])
            ->components([
                Section::make(__('admin.view_tabs.booking_summary'))
                    ->columns(2)
                    ->schema([
                        TextEntry::make('reference')->extraAttributes(['dir' => 'ltr'])
                            ->label(__('admin.transportation.field_reference'))
                            ->copyable(),
                        TextEntry::make('status')->extraAttributes(['dir' => 'auto'])
                            ->label(__('admin.transportation.field_status'))
                            ->badge()
                            ->formatStateUsing(fn (TransportationBookingStatus $state): string => $state->label())
                            ->color(fn (TransportationBookingStatus $state): string => $state->color()),
                    ]),

                Tabs::make(__('admin.view_tabs.details'))
                    ->id('transportation-booking-details')
                    ->contained(false)
                    ->scrollable(false)
                    ->persistTabInQueryString('details-tab')
                    ->tabs([
                        Tab::make(__('admin.view_tabs.booking'))
                            ->key('booking')
                            ->schema([
                                Section::make(__('admin.transportation.section_customer'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('customer_full_name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_customer_name')),
                                        TextEntry::make('customer_phone_e164')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation.field_customer_phone'))
                                            ->copyable(),
                                        TextEntry::make('customer_email')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation.field_customer_email'))
                                            ->placeholder('-'),
                                        TextEntry::make('created_at')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation.field_submitted_at'))
                                            ->dateTime('Y-m-d H:i'),
                                        TextEntry::make('customer_notes')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_customer_notes'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        Tab::make(__('admin.view_tabs.route_passengers'))
                            ->key('route_passengers')
                            ->schema([
                                Section::make(__('admin.transportation.section_trip'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('trip_type')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_trip_type'))
                                            ->badge()
                                            ->formatStateUsing(fn (TripType $state): string => $state->label()),
                                        TextEntry::make('pickup_at')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation.field_pickup_at'))
                                            ->dateTime('Y-m-d H:i'),
                                        TextEntry::make('pickup_location')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_pickup_location')),
                                        TextEntry::make('dropoff_location')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_dropoff_location')),
                                        TextEntry::make('return_at')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation.field_return_at'))
                                            ->dateTime('Y-m-d H:i')
                                            ->placeholder('-')
                                            ->visible(fn (TransportationBooking $record): bool => $record->isReturnTrip()),
                                        // The stored value may be null, which means "back to the
                                        // pickup point" — resolved on read so the page never
                                        // shows a blank where there is in fact an address.
                                        TextEntry::make('return_dropoff_location')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_return_dropoff_location'))
                                            ->state(fn (TransportationBooking $record): ?string => $record->effectiveReturnDropoffLocation())
                                            ->placeholder('-')
                                            ->visible(fn (TransportationBooking $record): bool => $record->isReturnTrip()),
                                        IconEntry::make('driver_waiting_requested')
                                            ->label(__('admin.transportation.field_driver_waiting_requested'))
                                            ->boolean(),
                                        TextEntry::make('estimated_waiting_minutes')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_estimated_waiting_minutes'))
                                            ->placeholder('-'),
                                        TextEntry::make('address_details')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_address_details'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                        // The exact point, where the guest dropped a pin rather
                                        // than only typing an address — a link to a map rather
                                        // than a pair of numbers, because a dispatcher on the
                                        // phone needs to see where it is, not read it out. Hidden
                                        // entirely when there is no pin: a booking taken from a
                                        // typed address has none, and an empty coordinate row
                                        // would read as a failure rather than a choice.
                                        TextEntry::make('pickup_coordinates')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_pickup_coordinates'))
                                            ->state(fn (TransportationBooking $record): ?string => $record->pickupCoordinates())
                                            ->url(fn (TransportationBooking $record): ?string => $record->pickupMapUrl())
                                            ->openUrlInNewTab()
                                            ->visible(fn (TransportationBooking $record): bool => $record->pickupCoordinates() !== null),
                                        TextEntry::make('dropoff_coordinates')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_dropoff_coordinates'))
                                            ->state(fn (TransportationBooking $record): ?string => $record->dropoffCoordinates())
                                            ->url(fn (TransportationBooking $record): ?string => $record->dropoffMapUrl())
                                            ->openUrlInNewTab()
                                            ->visible(fn (TransportationBooking $record): bool => $record->dropoffCoordinates() !== null),
                                    ]),

                                Section::make(__('admin.transportation.section_party'))
                                    ->columns(5)
                                    ->schema([
                                        TextEntry::make('adults_count')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_adults_count')),
                                        TextEntry::make('children_count')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_children_count')),
                                        TextEntry::make('young_children_count')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_young_children_count')),
                                        TextEntry::make('luggage_count')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_luggage_count'))
                                            ->placeholder('-'),
                                        TextEntry::make('total_passengers')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation.field_total_passengers'))
                                            ->state(fn (TransportationBooking $record): int => $record->total_passengers),
                                    ]),
                            ]),
                        Tab::make(__('admin.view_tabs.driver'))
                            ->key('driver')
                            ->schema([
                                Section::make(__('admin.transportation.section_administrative'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('confirmed_price_usd')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_confirmed_price_usd'))
                                            ->formatStateUsing(fn ($state): string => Money::formatWithCurrency($state))
                                            ->placeholder('-')
                                            // Said on the page itself, not only in the action's
                                            // modal: a reader must not take an agreed fare on a
                                            // completed trip as money collected.
                                            ->helperText(__('admin.transportation.price_not_collected_hint')),
                                        TextEntry::make('driver.name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_driver'))
                                            ->placeholder(__('admin.transportation.no_driver'))
                                            ->helperText(fn (TransportationBooking $record): ?string => $record->driver?->vehicle_summary),
                                        TextEntry::make('completedDriver.name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_completed_driver'))
                                            ->placeholder('-')
                                            ->visible(fn (TransportationBooking $record): bool => $record->completed_driver_id !== null),
                                        TextEntry::make('admin_notes')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_admin_notes'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                    ]),

                                // The money side of this booking, kept in its own section and
                                // worded so nothing on it can be read as something it is not: a
                                // commission is only ever present on a completed trip, and the
                                // collection status is a fact about a record, not an inference
                                // from the lifecycle.
                            ]),
                        Tab::make(__('admin.view_tabs.financials'))
                            ->key('financials')
                            ->schema([
                                Section::make(__('admin.transportation_finance.section_financial_summary'))
                                    ->visible(fn (): bool => (bool) auth('admin')->user()?->can('viewAny', TransportationCustomerCollection::class))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('collection_status')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation_finance.field_collection_status'))
                                            ->badge()
                                            ->state(fn (TransportationBooking $record): string => TransportationCollectionActions::collectionStatusLabel($record))
                                            ->color(fn (TransportationBooking $record): string => TransportationCollectionActions::collectionStatusColor($record)),
                                        TextEntry::make('customerCollection.amount_usd')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation_finance.field_collected_amount'))
                                            ->formatStateUsing(fn ($state): string => Money::formatWithCurrency($state))
                                            ->placeholder('-'),
                                        TextEntry::make('customerCollection.collected_at')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation_finance.field_collected_at'))
                                            ->dateTime('Y-m-d H:i')
                                            ->placeholder('-'),
                                        TextEntry::make('customerCollection.driver.name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation_finance.field_collecting_driver'))
                                            ->placeholder('-')
                                            ->helperText(fn (TransportationBooking $record): ?string => $record->hasRecordedCollection()
                                                ? __('admin.transportation_finance.collection_driver_helper')
                                                : null),
                                        TextEntry::make('driver_commission_percentage')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_driver_commission_percentage'))
                                            ->formatStateUsing(fn ($state): string => Money::format($state).'%')
                                            ->placeholder('-'),
                                        TextEntry::make('driver_commission_amount_usd')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.transportation.field_driver_commission_amount'))
                                            ->formatStateUsing(fn ($state): string => Money::formatWithCurrency($state))
                                            ->placeholder('-'),
                                        TextEntry::make('customerCollection.notes')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation_finance.field_collection_notes'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                    ]),

                                Section::make(__('admin.transportation_finance.section_refunds'))
                                    ->collapsible()
                                    ->visible(fn (TransportationBooking $record): bool => (bool) auth('admin')->user()?->can('viewAny', TransportationCollectionRefund::class)
                                        && ($record->customerCollection?->hasRefunds() ?? false))
                                    ->schema([
                                        RepeatableEntry::make('customerCollection.refunds')
                                            ->hiddenLabel()
                                            ->placeholder(__('admin.transportation_finance.refund_history_empty'))
                                            ->columns(['sm' => 2, 'xl' => 4])
                                            ->schema([
                                                TextEntry::make('amount_usd')->extraAttributes(['dir' => 'ltr'])
                                                    ->label(__('admin.transportation_finance.field_total_refunds'))
                                                    ->formatStateUsing(fn ($state): string => Money::formatWithCurrency($state)),
                                                TextEntry::make('funded_by')->extraAttributes(['dir' => 'auto'])
                                                    ->label(__('admin.transportation_finance.refund_funding_driver_cash'))
                                                    ->badge()
                                                    ->formatStateUsing(fn ($state): string => $state->label()),
                                                TextEntry::make('refunded_at')->extraAttributes(['dir' => 'ltr'])
                                                    ->label(__('admin.transportation_finance.field_settled_at'))
                                                    ->dateTime('Y-m-d H:i'),
                                                TextEntry::make('recordedBy.name')->extraAttributes(['dir' => 'auto'])
                                                    ->label(__('admin.transportation_finance.field_recorded_by'))
                                                    ->placeholder('-'),
                                            ]),
                                    ]),
                            ]),
                        Tab::make(__('admin.view_tabs.history'))
                            ->key('history')
                            ->schema([
                                Section::make(__('admin.transportation.section_lifecycle'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->collapsible()
                                    ->schema([
                                        TextEntry::make('in_review_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_in_review_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                                        TextEntry::make('reviewedBy.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_reviewed_by'))->placeholder('-'),
                                        TextEntry::make('confirmed_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_confirmed_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                                        TextEntry::make('confirmedBy.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_confirmed_by'))->placeholder('-'),
                                        TextEntry::make('completed_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_completed_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                                        TextEntry::make('completedBy.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_completed_by'))->placeholder('-'),
                                        TextEntry::make('cancelled_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_cancelled_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                                        TextEntry::make('cancelledBy.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.transportation.field_cancelled_by'))->placeholder('-'),
                                        TextEntry::make('cancellation_reason')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.transportation.field_cancellation_reason'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                    ]),

                                Section::make(__('admin.transportation.section_assignment_history'))
                                    ->collapsible()
                                    ->schema([
                                        RepeatableEntry::make('assignments')
                                            ->hiddenLabel()
                                            ->placeholder(__('admin.transportation.assignment_history_empty'))
                                            ->columns(['sm' => 2, 'xl' => 4])
                                            ->schema([
                                                TextEntry::make('previousDriver.name')->extraAttributes(['dir' => 'auto'])
                                                    ->label(__('admin.transportation.field_previous_driver'))
                                                    ->placeholder(__('admin.transportation.field_unassigned')),
                                                TextEntry::make('newDriver.name')->extraAttributes(['dir' => 'auto'])
                                                    ->label(__('admin.transportation.field_new_driver'))
                                                    ->placeholder(__('admin.transportation.field_unassigned')),
                                                TextEntry::make('assignedBy.name')->extraAttributes(['dir' => 'auto'])
                                                    ->label(__('admin.transportation.field_assigned_by'))
                                                    ->placeholder('-'),
                                                TextEntry::make('created_at')->extraAttributes(['dir' => 'ltr'])
                                                    ->label(__('admin.transportation.field_assigned_at'))
                                                    ->dateTime('Y-m-d H:i'),
                                            ]),
                                    ]),

                                Section::make(__('admin.transportation.section_activity'))
                                    ->collapsible()
                                    ->schema([
                                        RepeatableEntry::make('activities')
                                            ->hiddenLabel()
                                            ->placeholder(__('admin.transportation.activity_empty'))
                                            ->columns(['sm' => 2, 'xl' => 3])
                                            ->schema([
                                                TextEntry::make('description')->extraAttributes(['dir' => 'auto'])
                                                    ->label(__('admin.transportation.section_activity'))
                                                    ->formatStateUsing(fn (string $state): string => self::activityLabel($state)),
                                                TextEntry::make('causer.name')->extraAttributes(['dir' => 'auto'])
                                                    ->label(__('admin.transportation.field_assigned_by'))
                                                    ->placeholder('-'),
                                                TextEntry::make('created_at')->extraAttributes(['dir' => 'ltr'])
                                                    ->label(__('admin.transportation.field_assigned_at'))
                                                    ->dateTime('Y-m-d H:i'),
                                            ]),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['driver', 'customerCollection']))
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.transportation.field_reference'))
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                TextColumn::make('customer_full_name')
                    ->label(__('admin.transportation.field_customer_name'))
                    ->searchable()
                    ->description(fn (TransportationBooking $record): string => $record->customer_phone_e164),
                TextColumn::make('pickup_at')
                    ->label(__('admin.transportation.field_pickup_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('pickup_location')
                    ->label(__('admin.transportation.field_pickup_location'))
                    ->searchable()
                    ->limit(28),
                TextColumn::make('dropoff_location')
                    ->label(__('admin.transportation.field_dropoff_location'))
                    ->searchable()
                    ->limit(28),
                TextColumn::make('trip_type')
                    ->label(__('admin.transportation.field_trip_type'))
                    ->badge()
                    ->formatStateUsing(fn (TripType $state): string => $state->label()),
                TextColumn::make('total_passengers')
                    ->label(__('admin.transportation.field_total_passengers'))
                    ->state(fn (TransportationBooking $record): int => $record->total_passengers),
                TextColumn::make('driver.name')
                    ->label(__('admin.transportation.field_driver'))
                    ->placeholder(__('admin.transportation.no_driver'))
                    ->searchable(),
                TextColumn::make('confirmed_price_usd')
                    ->label(__('admin.transportation.field_confirmed_price_usd'))
                    ->money('USD')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.transportation.field_status'))
                    ->badge()
                    ->formatStateUsing(fn (TransportationBookingStatus $state): string => $state->label())
                    ->color(fn (TransportationBookingStatus $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('collection_status')
                    ->label(__('admin.transportation_finance.field_collection_status'))
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->can('viewAny', TransportationCustomerCollection::class))
                    ->badge()
                    ->state(fn (TransportationBooking $record): string => TransportationCollectionActions::collectionStatusLabel($record))
                    ->color(fn (TransportationBooking $record): string => TransportationCollectionActions::collectionStatusColor($record)),
                TextColumn::make('driver_commission_amount_usd')
                    ->label(__('admin.transportation.field_driver_commission_amount'))
                    ->money('USD')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('driver_waiting_requested')
                    ->label(__('admin.transportation.field_driver_waiting_requested'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.transportation.filter_status'))
                    ->multiple()
                    ->options(TransportationBookingStatus::options()),
                SelectFilter::make('trip_type')
                    ->label(__('admin.transportation.filter_trip_type'))
                    ->options(TripType::options()),
                SelectFilter::make('driver_id')
                    ->label(__('admin.transportation.filter_driver'))
                    ->searchable()
                    ->options(fn (): array => Driver::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all()),
                TernaryFilter::make('unassigned')
                    ->label(__('admin.transportation.filter_unassigned'))
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('driver_id'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('driver_id'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                TernaryFilter::make('driver_waiting_requested')
                    ->label(__('admin.transportation.filter_waiting_requested')),
                // The office's own queue: trips that have run but whose cash
                // has not been accounted for.
                TernaryFilter::make('awaiting_collection')
                    ->label(__('admin.transportation_finance.collection_awaiting'))
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->can('viewAny', TransportationCustomerCollection::class))
                    ->queries(
                        true: fn (Builder $query): Builder => $query
                            ->where('status', TransportationBookingStatus::Completed->value)
                            ->whereDoesntHave('customerCollection'),
                        false: fn (Builder $query): Builder => $query->whereHas('customerCollection'),
                        blank: fn (Builder $query): Builder => $query,
                    ),
                Filter::make('pickup_window')
                    ->schema([
                        DatePicker::make('pickup_from')
                            ->label(__('admin.transportation.filter_pickup_from')),
                        DatePicker::make('pickup_until')
                            ->label(__('admin.transportation.filter_pickup_until')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['pickup_from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('pickup_at', '>=', $date))
                        ->when($data['pickup_until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('pickup_at', '<=', $date))),
                TrashedFilter::make(),
            ])
            ->recordActions([
                ViewAction::make(),
                TransportationBookingActions::review(),
                TransportationBookingActions::confirm(),
                TransportationBookingActions::assignDriver(),
                TransportationBookingActions::complete(),
                TransportationCollectionActions::recordCollection(),
                TransportationBookingActions::cancel(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            // Newest request first, like every other queue in the panel.
            // `pickup_at` ascending made this a dispatch board — the next
            // trip at the top — which buried a transfer just requested for
            // a date further out. `pickup_at` remains a sortable column, so
            // the dispatch view is one click away.
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTransportationBookings::route('/'),
            'view' => ViewTransportationBooking::route('/{record}'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }

    /**
     * The trail stores machine keys ("transportation_booking.confirmed") so
     * an entry written months ago still reads correctly in either language.
     * The key is translated here, and shown as-is if no line exists for it.
     */
    private static function activityLabel(string $description): string
    {
        $key = 'admin.transportation.activity_'.str_replace('.', '_', $description);
        $translated = __($key);

        return $translated === $key ? $description : $translated;
    }
}
