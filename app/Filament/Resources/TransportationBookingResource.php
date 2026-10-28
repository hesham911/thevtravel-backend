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
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.transportation.section_customer'))
                ->columns(2)
                ->schema([
                    TextEntry::make('reference')
                        ->label(__('admin.transportation.field_reference'))
                        ->copyable(),
                    TextEntry::make('status')
                        ->label(__('admin.transportation.field_status'))
                        ->badge()
                        ->formatStateUsing(fn (TransportationBookingStatus $state): string => $state->label())
                        ->color(fn (TransportationBookingStatus $state): string => $state->color()),
                    TextEntry::make('customer_full_name')
                        ->label(__('admin.transportation.field_customer_name')),
                    TextEntry::make('customer_phone_e164')
                        ->label(__('admin.transportation.field_customer_phone'))
                        ->copyable(),
                    TextEntry::make('customer_email')
                        ->label(__('admin.transportation.field_customer_email'))
                        ->placeholder('-'),
                    TextEntry::make('created_at')
                        ->label(__('admin.transportation.field_submitted_at'))
                        ->dateTime(),
                    TextEntry::make('customer_notes')
                        ->label(__('admin.transportation.field_customer_notes'))
                        ->placeholder('-')
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.transportation.section_trip'))
                ->columns(2)
                ->schema([
                    TextEntry::make('trip_type')
                        ->label(__('admin.transportation.field_trip_type'))
                        ->badge()
                        ->formatStateUsing(fn (TripType $state): string => $state->label()),
                    TextEntry::make('pickup_at')
                        ->label(__('admin.transportation.field_pickup_at'))
                        ->dateTime(),
                    TextEntry::make('pickup_location')
                        ->label(__('admin.transportation.field_pickup_location')),
                    TextEntry::make('dropoff_location')
                        ->label(__('admin.transportation.field_dropoff_location')),
                    TextEntry::make('return_at')
                        ->label(__('admin.transportation.field_return_at'))
                        ->dateTime()
                        ->placeholder('-')
                        ->visible(fn (TransportationBooking $record): bool => $record->isReturnTrip()),
                    // The stored value may be null, which means "back to the
                    // pickup point" — resolved on read so the page never
                    // shows a blank where there is in fact an address.
                    TextEntry::make('return_dropoff_location')
                        ->label(__('admin.transportation.field_return_dropoff_location'))
                        ->state(fn (TransportationBooking $record): ?string => $record->effectiveReturnDropoffLocation())
                        ->placeholder('-')
                        ->visible(fn (TransportationBooking $record): bool => $record->isReturnTrip()),
                    IconEntry::make('driver_waiting_requested')
                        ->label(__('admin.transportation.field_driver_waiting_requested'))
                        ->boolean(),
                    TextEntry::make('estimated_waiting_minutes')
                        ->label(__('admin.transportation.field_estimated_waiting_minutes'))
                        ->placeholder('-'),
                    TextEntry::make('address_details')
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
                    TextEntry::make('pickup_coordinates')
                        ->label(__('admin.transportation.field_pickup_coordinates'))
                        ->state(fn (TransportationBooking $record): ?string => $record->pickupCoordinates())
                        ->url(fn (TransportationBooking $record): ?string => $record->pickupMapUrl())
                        ->openUrlInNewTab()
                        ->visible(fn (TransportationBooking $record): bool => $record->pickupCoordinates() !== null),
                    TextEntry::make('dropoff_coordinates')
                        ->label(__('admin.transportation.field_dropoff_coordinates'))
                        ->state(fn (TransportationBooking $record): ?string => $record->dropoffCoordinates())
                        ->url(fn (TransportationBooking $record): ?string => $record->dropoffMapUrl())
                        ->openUrlInNewTab()
                        ->visible(fn (TransportationBooking $record): bool => $record->dropoffCoordinates() !== null),
                ]),

            Section::make(__('admin.transportation.section_party'))
                ->columns(5)
                ->schema([
                    TextEntry::make('adults_count')->label(__('admin.transportation.field_adults_count')),
                    TextEntry::make('children_count')->label(__('admin.transportation.field_children_count')),
                    TextEntry::make('young_children_count')->label(__('admin.transportation.field_young_children_count')),
                    TextEntry::make('luggage_count')
                        ->label(__('admin.transportation.field_luggage_count'))
                        ->placeholder('-'),
                    TextEntry::make('total_passengers')
                        ->label(__('admin.transportation.field_total_passengers'))
                        ->state(fn (TransportationBooking $record): int => $record->total_passengers),
                ]),

            Section::make(__('admin.transportation.section_administrative'))
                ->columns(2)
                ->schema([
                    TextEntry::make('confirmed_price_usd')
                        ->label(__('admin.transportation.field_confirmed_price_usd'))
                        ->money('USD')
                        ->placeholder('-')
                        // Said on the page itself, not only in the action's
                        // modal: a reader must not take an agreed fare on a
                        // completed trip as money collected.
                        ->helperText(__('admin.transportation.price_not_collected_hint')),
                    TextEntry::make('driver.name')
                        ->label(__('admin.transportation.field_driver'))
                        ->placeholder(__('admin.transportation.no_driver'))
                        ->helperText(fn (TransportationBooking $record): ?string => $record->driver?->vehicle_summary),
                    TextEntry::make('completedDriver.name')
                        ->label(__('admin.transportation.field_completed_driver'))
                        ->placeholder('-')
                        ->visible(fn (TransportationBooking $record): bool => $record->completed_driver_id !== null),
                    TextEntry::make('admin_notes')
                        ->label(__('admin.transportation.field_admin_notes'))
                        ->placeholder('-')
                        ->columnSpanFull(),
                ]),

            // The money side of this booking, kept in its own section and
            // worded so nothing on it can be read as something it is not: a
            // commission is only ever present on a completed trip, and the
            // collection status is a fact about a record, not an inference
            // from the lifecycle.
            Section::make(__('admin.transportation_finance.section_financial_summary'))
                ->columns(2)
                ->schema([
                    TextEntry::make('collection_status')
                        ->label(__('admin.transportation_finance.field_collection_status'))
                        ->badge()
                        ->state(fn (TransportationBooking $record): string => TransportationCollectionActions::collectionStatusLabel($record))
                        ->color(fn (TransportationBooking $record): string => TransportationCollectionActions::collectionStatusColor($record)),
                    TextEntry::make('customerCollection.amount_usd')
                        ->label(__('admin.transportation_finance.field_collected_amount'))
                        ->money('USD')
                        ->placeholder('-'),
                    TextEntry::make('customerCollection.collected_at')
                        ->label(__('admin.transportation_finance.field_collected_at'))
                        ->dateTime()
                        ->placeholder('-'),
                    TextEntry::make('customerCollection.driver.name')
                        ->label(__('admin.transportation_finance.field_collecting_driver'))
                        ->placeholder('-')
                        ->helperText(fn (TransportationBooking $record): ?string => $record->hasRecordedCollection()
                            ? __('admin.transportation_finance.collection_driver_helper')
                            : null),
                    TextEntry::make('driver_commission_percentage')
                        ->label(__('admin.transportation.field_driver_commission_percentage'))
                        ->formatStateUsing(fn ($state): string => Money::format($state).'%')
                        ->placeholder('-'),
                    TextEntry::make('driver_commission_amount_usd')
                        ->label(__('admin.transportation.field_driver_commission_amount'))
                        ->money('USD')
                        ->placeholder('-'),
                    TextEntry::make('customerCollection.notes')
                        ->label(__('admin.transportation_finance.field_collection_notes'))
                        ->placeholder('-')
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.transportation_finance.section_refunds'))
                ->collapsed()
                ->visible(fn (TransportationBooking $record): bool => $record->customerCollection?->hasRefunds() ?? false)
                ->schema([
                    RepeatableEntry::make('customerCollection.refunds')
                        ->hiddenLabel()
                        ->placeholder(__('admin.transportation_finance.refund_history_empty'))
                        ->columns(4)
                        ->schema([
                            TextEntry::make('amount_usd')
                                ->label(__('admin.transportation_finance.field_total_refunds'))
                                ->money('USD'),
                            TextEntry::make('funded_by')
                                ->label(__('admin.transportation_finance.refund_funding_driver_cash'))
                                ->badge()
                                ->formatStateUsing(fn ($state): string => $state->label()),
                            TextEntry::make('refunded_at')
                                ->label(__('admin.transportation_finance.field_settled_at'))
                                ->dateTime(),
                            TextEntry::make('recordedBy.name')
                                ->label(__('admin.transportation_finance.field_recorded_by'))
                                ->placeholder('-'),
                        ]),
                ]),

            Section::make(__('admin.transportation.section_lifecycle'))
                ->columns(2)
                ->collapsed()
                ->schema([
                    TextEntry::make('in_review_at')->label(__('admin.transportation.field_in_review_at'))->dateTime()->placeholder('-'),
                    TextEntry::make('reviewedBy.name')->label(__('admin.transportation.field_reviewed_by'))->placeholder('-'),
                    TextEntry::make('confirmed_at')->label(__('admin.transportation.field_confirmed_at'))->dateTime()->placeholder('-'),
                    TextEntry::make('confirmedBy.name')->label(__('admin.transportation.field_confirmed_by'))->placeholder('-'),
                    TextEntry::make('completed_at')->label(__('admin.transportation.field_completed_at'))->dateTime()->placeholder('-'),
                    TextEntry::make('completedBy.name')->label(__('admin.transportation.field_completed_by'))->placeholder('-'),
                    TextEntry::make('cancelled_at')->label(__('admin.transportation.field_cancelled_at'))->dateTime()->placeholder('-'),
                    TextEntry::make('cancelledBy.name')->label(__('admin.transportation.field_cancelled_by'))->placeholder('-'),
                    TextEntry::make('cancellation_reason')
                        ->label(__('admin.transportation.field_cancellation_reason'))
                        ->placeholder('-')
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.transportation.section_assignment_history'))
                ->collapsed()
                ->schema([
                    RepeatableEntry::make('assignments')
                        ->hiddenLabel()
                        ->placeholder(__('admin.transportation.assignment_history_empty'))
                        ->columns(4)
                        ->schema([
                            TextEntry::make('previousDriver.name')
                                ->label(__('admin.transportation.field_previous_driver'))
                                ->placeholder(__('admin.transportation.field_unassigned')),
                            TextEntry::make('newDriver.name')
                                ->label(__('admin.transportation.field_new_driver'))
                                ->placeholder(__('admin.transportation.field_unassigned')),
                            TextEntry::make('assignedBy.name')
                                ->label(__('admin.transportation.field_assigned_by'))
                                ->placeholder('-'),
                            TextEntry::make('created_at')
                                ->label(__('admin.transportation.field_assigned_at'))
                                ->dateTime(),
                        ]),
                ]),

            Section::make(__('admin.transportation.section_activity'))
                ->collapsed()
                ->schema([
                    RepeatableEntry::make('activities')
                        ->hiddenLabel()
                        ->placeholder(__('admin.transportation.activity_empty'))
                        ->columns(3)
                        ->schema([
                            TextEntry::make('description')
                                ->label(__('admin.transportation.section_activity'))
                                ->formatStateUsing(fn (string $state): string => self::activityLabel($state)),
                            TextEntry::make('causer.name')
                                ->label(__('admin.transportation.field_assigned_by'))
                                ->placeholder('-'),
                            TextEntry::make('created_at')
                                ->label(__('admin.transportation.field_assigned_at'))
                                ->dateTime(),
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
            ->defaultSort('pickup_at', 'asc');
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
