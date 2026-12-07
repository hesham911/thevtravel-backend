<?php

namespace App\Filament\Resources\JourneyDepartureResource\RelationManagers;

use App\Enums\Journeys\CustomerCollectionStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Filament\Resources\JourneyBookingResource;
use App\Filament\Resources\JourneyDepartureResource\Actions\JourneyDepartureActions;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The bookings travelling on this departure — who is on board, what they
 * agreed to pay, and what they still owe.
 *
 * Read-only except for the one action that belongs here: taking a booking
 * off the van. Everything about the booking itself — its price, its status,
 * its payments — is edited on the booking's own screen, behind the booking's
 * own permissions, and the reference links straight to it.
 *
 * The money columns are READ from each booking's own records: the agreed
 * price from its immutable snapshot, the collected amount derived from its
 * payments, the balance from the difference. Merging never changes any of
 * them, which is the property these columns exist to make visible — an
 * operator can see that sharing a van did nothing to what a customer owes.
 *
 * Cancelled bookings are shown rather than hidden. They stay attached
 * because which van a cancelled party was on is worth knowing, and they are
 * marked and excluded from every operational figure because the people are
 * not coming. Hiding them would make the head count above unexplainable.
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
            ->emptyStateDescription(__('admin.journey_departures.no_bookings_yet_hint'))
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.journey_bookings.reference'))
                    ->searchable()
                    ->url(fn (JourneyBooking $record): string => JourneyBookingResource::getUrl('view', ['record' => $record]))
                    ->color('primary'),

                TextColumn::make('customer_full_name')
                    ->label(__('admin.journey_bookings.customer_full_name'))
                    ->searchable()
                    // Marked when the party is not coming, so the head count
                    // above reads correctly at a glance.
                    ->description(fn (JourneyBooking $record): ?string => $record->status === JourneyBookingStatus::Cancelled
                        ? __('admin.journey_bookings.status_cancelled')
                        : null),

                // The type the customer bought, not the way the departure is
                // being run. A private booking on a shared departure is
                // still a private booking, and its agreement is why the
                // sharing had to be authorized.
                TextColumn::make('booking_type')
                    ->label(__('admin.journey_bookings.field_booking_type'))
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (JourneyBookingType $state): string => $state->label()),

                TextColumn::make('total_travellers')
                    ->label(__('admin.journey_departures.field_passenger_count'))
                    ->state(fn (JourneyBooking $record): int => $record->total_travellers),

                TextColumn::make('status')
                    ->label(__('admin.journey_bookings.booking_status'))
                    ->badge()
                    ->formatStateUsing(fn (JourneyBookingStatus $state): string => $state->label())
                    ->color(fn (JourneyBookingStatus $state): string => $state->color()),

                // The customer's own agreed figure, read from their booking.
                TextColumn::make('payable_price')
                    ->label(__('admin.journey_departures.revenue_usd'))
                    ->state(fn (JourneyBooking $record): ?string => self::hasAgreedPrice($record)
                        ? Money::formatWithCurrency($record->payablePrice())
                        : null)
                    ->placeholder('—')
                    ->visible(fn (): bool => self::readsFinancials()),

                TextColumn::make('collected')
                    ->label(__('admin.journey_bookings.collected_amount'))
                    ->state(fn (JourneyBooking $record): string => Money::formatWithCurrency($record->collectedAmount()))
                    ->visible(fn (): bool => self::readsFinancials()),

                TextColumn::make('outstanding')
                    ->label(__('admin.journey_bookings.outstanding_amount'))
                    ->state(fn (JourneyBooking $record): ?string => self::hasAgreedPrice($record)
                        ? Money::formatWithCurrency($record->outstandingCustomerAmount())
                        : null)
                    // A dash for an unknown balance, never a zero: a booking
                    // nobody has priced does not owe nothing.
                    ->placeholder('—')
                    ->badge()
                    ->color(fn (JourneyBooking $record): string => $record->collectionStatus() === CustomerCollectionStatus::FullyPaid
                        ? 'success'
                        : 'warning')
                    ->visible(fn (): bool => self::readsFinancials()),
            ])
            ->recordActions([
                JourneyDepartureActions::removeBooking(),
                JourneyDepartureActions::reassignBooking(),
            ])
            // The collections are loaded for the whole page, so three
            // financial columns over twenty bookings are not sixty reads.
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['children', 'customerCollections']))
            // Assignment happens from the departure's own header, where the
            // projection of what the selection does to the vehicle and the
            // margin is shown before it commits.
            ->headerActions([]);
    }

    /**
     * Whether anybody has priced this booking yet.
     *
     * A booking priced on request has no figure, and its balance is unknown
     * rather than nothing: payablePrice() reads an absent price as 0.00,
     * which is correct arithmetic and the wrong thing to put in a column
     * headed "still outstanding".
     */
    private static function hasAgreedPrice(JourneyBooking $booking): bool
    {
        return $booking->final_price_amount !== null || $booking->original_price_amount !== null;
    }

    private static function readsFinancials(): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials');
    }
}
