<?php

namespace App\Filament\Resources\JourneyDepartureResource\RelationManagers;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Filament\Resources\JourneyBookingResource;
use App\Filament\Resources\JourneyDepartureResource\Actions\JourneyDepartureActions;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The bookings travelling on this departure.
 *
 * Read-only except for the one action that belongs here: taking a booking
 * off the van. Everything about the booking itself — its price, its status,
 * its guide — is edited on the booking's own screen, behind the booking's
 * own permissions.
 *
 * Cancelled bookings are shown rather than hidden. They stay attached
 * because which van a cancelled party was on is worth knowing, and they are
 * struck through and excluded from every operational figure because the
 * people are not coming. Hiding them would make the head count above
 * unexplainable.
 */
class BookingsRelationManager extends RelationManager
{
    protected static string $relationship = 'bookings';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.journey_departures.section_bookings');
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('reference')
            ->defaultSort('reference')
            ->emptyStateHeading(__('admin.journey_departures.no_bookings_yet'))
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.journey_bookings.reference'))
                    ->searchable()
                    ->url(fn (JourneyBooking $record): string => JourneyBookingResource::getUrl('view', ['record' => $record]))
                    ->color('primary'),

                TextColumn::make('customer_full_name')
                    ->label(__('admin.journey_bookings.customer_full_name'))
                    ->searchable()
                    // Struck through when the party is not coming, so the
                    // head count above reads correctly at a glance.
                    ->description(fn (JourneyBooking $record): ?string => $record->status === JourneyBookingStatus::Cancelled
                        ? __('admin.journey_bookings.status_cancelled')
                        : null),

                TextColumn::make('status')
                    ->label(__('admin.journey_bookings.booking_status'))
                    ->badge()
                    ->formatStateUsing(fn (JourneyBookingStatus $state): string => $state->label())
                    ->color(fn (JourneyBookingStatus $state): string => $state->color()),

                TextColumn::make('total_travellers')
                    ->label(__('admin.journey_departures.field_passenger_count'))
                    ->state(fn (JourneyBooking $record): int => $record->total_travellers),

                // The customer's own agreed figure, read from their booking.
                // Merging never changes it, which is the property this column
                // exists to make visible.
                TextColumn::make('payable_price')
                    ->label(__('admin.journey_departures.revenue_usd'))
                    ->state(fn (JourneyBooking $record): string => Money::formatWithCurrency($record->payablePrice()))
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
            ])
            ->recordActions([
                JourneyDepartureActions::removeBooking(),
                JourneyDepartureActions::reassignBooking(),
            ])
            // Assignment happens from the departure's header, where the
            // projection of what the merge does to the vehicle and the
            // margin is shown before it commits.
            ->headerActions([]);
    }
}
