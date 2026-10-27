<?php

namespace App\Filament\Resources\DriverResource\RelationManagers;

use App\Filament\Resources\TransportationBookingResource;
use App\Models\TransportationBooking;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The trips already behind this driver, most recent first. Read-only for the
 * same reason as the upcoming list — see UpcomingBookingsRelationManager.
 */
class PreviousBookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'previousBookings';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.transportation.field_previous_bookings');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.transportation.field_reference'))
                    ->searchable(),
                TextColumn::make('pickup_at')
                    ->label(__('admin.transportation.field_pickup_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('pickup_location')
                    ->label(__('admin.transportation.field_pickup_location'))
                    ->limit(30),
                TextColumn::make('dropoff_location')
                    ->label(__('admin.transportation.field_dropoff_location'))
                    ->limit(30),
                TextColumn::make('status')
                    ->label(__('admin.transportation.field_status'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state->label())
                    ->color(fn ($state): string => $state->color()),
                TextColumn::make('confirmed_price_usd')
                    ->label(__('admin.transportation.field_confirmed_price_usd'))
                    ->money('USD')
                    ->placeholder('-'),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (TransportationBooking $record): string => TransportationBookingResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('pickup_at', 'desc')
            ->paginated([5, 10, 25]);
    }
}
