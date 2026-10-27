<?php

namespace App\Filament\Resources\DriverResource\RelationManagers;

use App\Enums\Transportation\RefundFundingSource;
use App\Filament\Resources\TransportationBookingResource;
use App\Models\TransportationCollectionRefund;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Refunds and corrections recorded against this driver's collections.
 *
 * The funding source is the first column after the amount, because it is the
 * column that decides whether the driver still owes the money: a
 * driver-funded refund discharged the obligation, a company-funded one did
 * not.
 *
 * Read-only. A refund is recorded from the booking it belongs to, and once
 * posted it stays on the record.
 */
class CollectionRefundsRelationManager extends RelationManager
{
    protected static string $relationship = 'collectionRefunds';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.transportation_finance.section_refunds');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('collection.booking.reference')
                    ->label(__('admin.transportation.field_reference'))
                    ->searchable(),
                TextColumn::make('amount_usd')
                    ->label(__('admin.transportation_finance.field_total_refunds'))
                    ->money('USD')
                    ->sortable(),
                TextColumn::make('funded_by')
                    ->label(__('admin.transportation_finance.refund_funding_driver_cash'))
                    ->badge()
                    ->formatStateUsing(fn (RefundFundingSource $state): string => $state->label())
                    ->color(fn (RefundFundingSource $state): string => $state->reducesCompanyReceivable() ? 'warning' : 'gray'),
                TextColumn::make('refunded_at')
                    ->label(__('admin.transportation_finance.field_settled_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('recordedBy.name')
                    ->label(__('admin.transportation_finance.field_recorded_by'))
                    ->placeholder('-'),
                TextColumn::make('reference')
                    ->label(__('admin.transportation_finance.field_settlement_reference'))
                    ->placeholder('-'),
                TextColumn::make('notes')
                    ->label(__('admin.transportation_finance.field_settlement_notes'))
                    ->limit(30)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('funded_by')
                    ->label(__('admin.transportation_finance.refund_funding_driver_cash'))
                    ->options(RefundFundingSource::options()),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label(__('admin.transportation.bookings_model_label'))
                    ->url(fn (TransportationCollectionRefund $record): string => TransportationBookingResource::getUrl('view', [
                        'record' => $record->collection->transportation_booking_id,
                    ])),
            ])
            ->emptyStateHeading(__('admin.transportation_finance.refund_history_empty'))
            ->defaultSort('refunded_at', 'desc')
            ->paginated([10, 25, 50]);
    }
}
