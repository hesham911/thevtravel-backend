<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;

/**
 * Marks one customer's booking as performed, as part of completing the
 * departure that performed it.
 *
 * NOT an independent operation, and deliberately no longer offered as one.
 * A booking is performed because the van it was on went out: two facts, one
 * event. When each could be completed on its own an administrator had to
 * remember to do both, in order, for every booking — and a departure marked
 * performed with its bookings left confirmed, or bookings completed with no
 * departure ever closed, were both one forgotten click away. Those are not
 * states the business has; they were states the software allowed.
 *
 * So there is one entry point, CompleteJourneyDeparture, and this is the
 * step it runs per booking inside its own transaction. Hence `asPartOf`
 * rather than `handle`: the name is the precondition. There is no public
 * method here that completes a booking by itself.
 *
 * No driver earning is written here. The transportation fee belongs to the
 * departure and is frozen once, when the departure completes. Freezing it
 * per booking is what used to pay one driver several times for one van:
 * three bookings on a merged departure produced three earnings for a single
 * morning's work.
 *
 * Authorization and the departure's own state are checked by the caller,
 * once for the whole operation, rather than re-checked per booking — which
 * would let a partial completion through if a check passed for some bookings
 * and failed for others.
 */
class CompleteJourneyBooking
{
    /**
     * Completes one booking that travelled on a departure being completed.
     *
     * Runs inside the caller's transaction, so a refusal here rolls the
     * whole completion back: no booking is left completed on a departure
     * that did not close, and no earning is frozen for an operation whose
     * bookings did not all move.
     */
    public function asPartOf(JourneyDeparture $departure, JourneyBooking $booking, Admin $admin): JourneyBooking
    {
        $booking->refreshForUpdate();

        if ($booking->journey_departure_id !== $departure->getKey()) {
            throw JourneyBookingException::bookingNotOnJourney();
        }

        if (! $booking->status->canTransitionTo(JourneyBookingStatus::Completed)) {
            throw JourneyBookingException::invalidTransition($booking->status, JourneyBookingStatus::Completed);
        }

        $booking->forceFill([
            'status' => JourneyBookingStatus::Completed,
            'completed_at' => now(),
            'completed_by_admin_id' => $admin->getKey(),
        ])->save();

        $booking->refresh();

        activity('journeys')
            ->performedOn($booking)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $booking->reference,
                'journey_departure_id' => $departure->getKey(),
                'departure_reference' => $departure->reference,
                'currency' => $booking->currency,
                // Said plainly in the trail: completing a journey is not a
                // statement that anybody paid or was paid.
                'customer_collection_status' => $booking->collectionStatus()->value,
                'outstanding_customer_amount' => $booking->outstandingCustomerAmount(),
                'completed_with_departure' => true,
            ])
            ->log('journey_booking.completed');

        return $booking;
    }
}
