<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Journeys\JourneyBusinessDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Moves a booking's travel date, while the date is still being agreed.
 *
 * A customer asks for a date and the office often comes back with another
 * one — so this exists, and it is deliberately limited to the part of the
 * booking's life where the date is still a proposal. Once the booking is
 * confirmed the date is part of what both sides agreed and is not quietly
 * editable; changing it then means cancelling and re-booking, which leaves
 * the financial history intact and visible.
 *
 * `requested_travel_date` is never touched: what the customer originally
 * asked for stays answerable for ever.
 *
 * The price is NOT rewritten here. The original quote is an immutable
 * record of what was calculated when the request arrived; a new date
 * produces a new quote that an administrator can see beside it (see
 * JourneyBookingPricing::requote) and agree through the price override,
 * with a reason, like any other change to the money.
 */
class UpdateJourneyBookingSchedule
{
    public function __construct(private readonly JourneyBookingPricing $pricing) {}

    public function handle(JourneyBooking $booking, Admin $admin, string|Carbon $travelDate): JourneyBooking
    {
        if (! $admin->can('update', $booking)) {
            throw JourneyBookingException::unauthorized();
        }

        if ($booking->isConfirmed() || $booking->status->isFinal()) {
            throw JourneyBookingException::travelDateLocked();
        }

        $date = $travelDate instanceof Carbon ? $travelDate->copy()->startOfDay() : Carbon::parse($travelDate)->startOfDay();

        if ($date->toDateString() < JourneyBusinessDate::today()->toDateString()) {
            throw JourneyBookingException::travelDateInPast();
        }

        $previous = DB::transaction(function () use ($booking, $date): string {
            $booking->refreshForUpdate();

            if ($booking->isConfirmed() || $booking->status->isFinal()
                || ($booking->journey_departure_id !== null && ! $booking->travel_date->isSameDay($date))) {
                throw JourneyBookingException::travelDateLocked();
            }

            $previous = $booking->travel_date->toDateString();
            $booking->forceFill(['travel_date' => $date->toDateString()])->save();

            return $previous;
        });

        activity('journeys')
            ->performedOn($booking)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $booking->reference,
                'from' => $previous,
                'to' => $date->toDateString(),
                // What the same party would be quoted for the new date, so
                // the trail shows what the move was worth at the time.
                //
                // tryRequote(), not requote(): the journey may no longer be
                // priceable — a cost was removed, the exchange rate was
                // cleared, or the party no longer suits its booking type.
                // None of that is a reason to refuse a date change, and a
                // trail entry must never be the thing that blocks one. Null
                // records honestly that no comparison was available.
                'requote_total' => $this->pricing->tryRequote($booking->fresh(['children', 'journey']))?->total,
            ])
            ->log('journey_booking.travel_date_changed');

        return $booking->refresh();
    }
}
