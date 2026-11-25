<?php

namespace App\Filament\Resources\DriverResource\RelationManagers;

use App\Filament\Resources\TransportationBookingResource;
use App\Models\TransportationCustomerCollection;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Fares this driver collected from customers, newest first.
 *
 * Read-only. A collection is immutable once posted — a correction is a
 * refund entry recorded from the booking it belongs to — so the only action
 * here is a link through to that booking.
 *
 * Visibility follows the collection policy rather than the driver one, so
 * someone who may manage the roster but not read the books does not see the
 * money.
 */
class CustomerCollectionsRelationManager extends RelationManager
{
    protected static string $relationship = 'customerCollections';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.transportation_finance.section_collections');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('booking.reference')
                    ->label(__('admin.transportation.field_reference'))
                    ->searchable(),
                TextColumn::make('amount_usd')
                    ->label(__('admin.transportation_finance.field_collected_amount'))
                    ->money('USD')
                    ->sortable(),
                TextColumn::make('collected_at')
                    ->label(__('admin.transportation_finance.field_collected_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('outstanding_amount_usd')
                    ->label(__('admin.transportation_finance.field_collection_after_driver_refunds'))
                    ->state(fn (TransportationCustomerCollection $record): string => $record->outstanding_amount_usd)
                    ->money('USD')
                    // Per-collection, ignoring handovers: what is left of this
                    // fare after any refund, not this driver's balance.
                    ->tooltip(__('admin.transportation_finance.collection_after_driver_refunds_helper')),
                TextColumn::make('recordedBy.name')
                    ->label(__('admin.transportation_finance.field_recorded_by'))
                    ->placeholder('-'),
                TextColumn::make('notes')
                    ->label(__('admin.transportation_finance.field_collection_notes'))
                    ->limit(30)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label(__('admin.transportation.bookings_model_label'))
                    ->url(fn (TransportationCustomerCollection $record): string => TransportationBookingResource::getUrl('view', [
                        'record' => $record->transportation_booking_id,
                    ])),
            ])
            ->emptyStateHeading(__('admin.transportation_finance.collection_history_empty'))
            ->defaultSort('collected_at', 'desc')
            ->paginated([10, 25, 50]);
    }
}
