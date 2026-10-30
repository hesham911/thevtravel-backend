<?php

namespace App\Filament\Resources\TourGuideResource\RelationManagers;

use App\Filament\Resources\JourneyBookingResource;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The journeys this guide has been put on — which is also their financial
 * history, because each one carries the fee agreed for it and whether the
 * company has paid it.
 *
 * Read-only: a guide is assigned from the booking, through the action that
 * records the agreement, never by editing a row in a list. The only action
 * is a link through to the booking itself.
 *
 * Visibility follows the booking policy, not the guide one, so someone who
 * may manage the roster but not read bookings does not see customers'
 * journeys here.
 */
class JourneyBookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'journeyBookings';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.journey_bookings.plural_label');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.journey_bookings.reference'))
                    ->searchable(),
                TextColumn::make('journey.title')
                    ->label(__('admin.journey_bookings.journey'))
                    ->limit(30),
                TextColumn::make('travel_date')
                    ->label(__('admin.journey_bookings.travel_date'))
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.journey_bookings.booking_status'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state->label())
                    ->color(fn ($state): string => $state->color()),
                TextColumn::make('tour_guide_fee_amount')
                    ->label(__('admin.journey_bookings.tour_guide_fee'))
                    ->formatStateUsing(fn (?string $state): string => $state === null
                        ? '-'
                        : Money::formatWithCurrency($state))
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
                IconColumn::make('tour_guide_paid_at')
                    ->label(__('admin.journey_bookings.tour_guide_payment_status'))
                    ->boolean()
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (JourneyBooking $record): string => JourneyBookingResource::getUrl('view', ['record' => $record])),
            ])
            // Newest booking first, matching the Journey Bookings list
            // this panel is a slice of.
            ->defaultSort('created_at', 'desc');
    }
}
