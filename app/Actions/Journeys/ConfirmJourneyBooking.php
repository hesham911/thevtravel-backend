<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\DB;

/**
 * Confirms the COMMERCIAL agreement with the customer: the date and the
 * price are settled, and the company has promised the journey will run.
 *
 * What confirmation requires, and why:
 *
 *   a final price   the figure the company has committed to and will
 *                   collect against. Where no override was agreed, the
 *                   backend's own quote becomes the final price here — the
 *                   two are not left ambiguous. A journey with no price at
 *                   all ("price on request") cannot be confirmed until an
 *                   administrator agrees one.
 *
 * And that is the whole list. It used to also demand a departure, a driver
 * and a guide, which inverted the business: a customer books today for a
 * date next month, the office confirms their booking today, and the van and
 * the guide are arranged nearer the time when the office knows what else is
 * going out that morning. Requiring the crew up front left an administrator
 * with two choices — refuse to confirm a paying customer, or invent a
 * placeholder driver, a placeholder guide and an artificial departure to get
 * past the check. Both are worse than the thing the check was guarding
 * against.
 *
 * Operational preparation is enforced where it actually matters: a departure
 * cannot be COMPLETED without a driver and an agreed fee (see
 * CompleteJourneyDeparture). That is the point at which a missing crew would
 * mean an operation nobody is owed for, and it is late enough that the
 * office has the facts.
 *
 * Four independent things, confirmed independently:
 *
 *   commercial confirmation   this action — the customer agreement
 *   operational planning      a departure the booking joins
 *   resource assignment       a driver and a guide, with their fees
 *   execution readiness       checked at completion
 *
 * What confirmation deliberately does NOT do: it pays nobody and collects
 * nothing. Confirming a booking has never meant money moved in either
 * direction, and wiring the two together is how a payment gets recorded that
 * never happened.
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

            // Read for the audit trail only. A booking confirmed before
            // anything operational exists is the ordinary case, so this is
            // null more often than not and nothing below depends on it.
            $departure = $booking->departure;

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
                    // From the departure where there is one, and null where
                    // there is not — which is a true record of an
                    // uncrewed-but-confirmed booking rather than a gap. The
                    // booking no longer owns a crew, and reading absent
                    // attributes off it would have logged silent nulls.
                    'departure_reference' => $departure?->reference,
                    'driver_id' => $departure?->driver_id,
                    'tour_guide_id' => $departure?->tour_guide_id,
                    'travel_date' => $booking->travel_date->toDateString(),
                ])
                ->log('journey_booking.confirmed');

            return $booking->refresh();
        });
    }
}
