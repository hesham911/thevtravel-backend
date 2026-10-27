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
 * The trips still ahead of this driver.
 *
 * Read-only: a booking's driver is changed from the booking, through the
 * assignment action that records the change in history — never by editing a
 * row in a list here, which would leave no trail. The only action is a link
 * through to the booking itself.
 *
 * Visibility follows the booking policy, not the driver one
 * (RelationManager::canViewForRecord checks `viewAny` on the related model),
 * so someone who may manage the roster but not read bookings does not see
 * customers' trips here.
 */
class UpcomingBookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'upcomingBookings';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.transportation.field_upcoming_bookings');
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
                TextColumn::make('trip_type')
                    ->label(__('admin.transportation.field_trip_type'))
                    ->formatStateUsing(fn ($state): string => $state->label()),
                TextColumn::make('status')
                    ->label(__('admin.transportation.field_status'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state->label())
                    ->color(fn ($state): string => $state->color()),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (TransportationBooking $record): string => TransportationBookingResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('pickup_at')
            ->paginated([5, 10, 25]);
    }
}
