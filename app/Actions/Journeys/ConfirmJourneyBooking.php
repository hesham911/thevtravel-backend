<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\DB;

/**
 * Confirms a journey: the date, the price, the driver and the guide are all
 * agreed, and the booking becomes something the company has promised.
 *
 * What confirmation requires, and why:
 *
 *   a final price   the driver will collect this figure in cash and is
 *                   accountable for it. Where no override was agreed, the
 *                   backend's own quote becomes the final price here — the
 *                   two are not left ambiguous. A journey with no price at
 *                   all ("price on request") cannot be confirmed until an
 *                   administrator agrees one.
 *   a driver        somebody has to run it and collect the money.
 *   a tour guide    the guide is paid before the journey, so the obligation
 *                   has to exist before the company commits.
 *
 * What confirmation deliberately does NOT do: it pays nobody. The guide's
 * payment is a separate, manual act with its own record — confirming a
 * booking has never meant money left the account, and wiring the two
 * together is how a payment gets recorded that never happened.
 */
class ConfirmJourneyBooking
{
    public function handle(JourneyBooking $booking, Admin $admin): JourneyBooking
    {
        if (! $admin->can('confirm', $booking)) {
            throw JourneyBookingException::unauthorized();
        }

        return DB::transaction(function () use ($booking, $admin): JourneyBooking {
            $booking->refreshForUpdate();

            if (! $booking->status->canTransitionTo(JourneyBookingStatus::Confirmed)) {
                throw JourneyBookingException::invalidTransition($booking->status, JourneyBookingStatus::Confirmed);
            }

            // The agreed price, or the quote if nobody moved it.
            $finalPrice = Money::parse($booking->final_price_amount ?? $booking->original_price_amount);

            if ($finalPrice === null) {
                throw JourneyBookingException::confirmationNeedsPrice();
            }

            if ($booking->driver_id === null) {
                throw JourneyBookingException::confirmationNeedsDriver();
            }

            if ($booking->tour_guide_id === null) {
                throw JourneyBookingException::confirmationNeedsTourGuide();
            }

            $booking->forceFill([
                'status' => JourneyBookingStatus::Confirmed,
                'final_price_amount' => $finalPrice,
                'confirmed_at' => now(),
                'confirmed_by_admin_id' => $admin->getKey(),
            ])->save();

            activity('journeys')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'final_price_amount' => $finalPrice,
                    'currency' => $booking->currency,
                    'driver_id' => $booking->driver_id,
                    'tour_guide_id' => $booking->tour_guide_id,
                    'travel_date' => $booking->travel_date->toDateString(),
                ])
                ->log('journey_booking.confirmed');

            return $booking->refresh();
        });
    }
}
