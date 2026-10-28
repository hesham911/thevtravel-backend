<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use Illuminate\Support\Facades\DB;

/**
 * Marks a journey as performed, and freezes what the driver earned on it.
 *
 * Completion is an operational statement made by an administrator who knows
 * the journey happened. It is never inferred from money: a collected fare
 * is not evidence that the journey ran, and this action is the only thing
 * that says it did.
 *
 * Two columns are written once here and never recomputed:
 *
 *   completed_driver_id                 who actually ran it. Reassigning
 *                                       the booking afterwards cannot move
 *                                       the earning to someone else.
 *   driver_compensation_earned_amount   what they earned, worked out from
 *                                       the agreement and the final price
 *                                       as they stood at this moment.
 *
 * The driver ledger reads that frozen amount and nothing else, which is
 * what makes a settlement run months later reproduce exactly what was owed.
 *
 * Idempotent: completing an already-completed booking is refused by the
 * transition rules rather than silently posting a second earning.
 */
class CompleteJourneyBooking
{
    public function handle(JourneyBooking $booking, Admin $admin): JourneyBooking
    {
        if (! $admin->can('complete', $booking)) {
            throw JourneyBookingException::unauthorized();
        }

        if (! $booking->status->canTransitionTo(JourneyBookingStatus::Completed)) {
            throw JourneyBookingException::invalidTransition($booking->status, JourneyBookingStatus::Completed);
        }

        if ($booking->driver_id === null) {
            throw JourneyBookingException::confirmationNeedsDriver();
        }

        $earned = $booking->agreedDriverCompensation();

        if ($earned === null) {
            throw JourneyFinanceException::completionNeedsCompensation();
        }

        DB::transaction(function () use ($booking, $admin, $earned): void {
            // The row is locked for the write: two administrators pressing
            // "completed" at the same moment must not both freeze an
            // earning onto it.
            $locked = JourneyBooking::query()->lockForUpdate()->findOrFail($booking->getKey());

            if ($locked->status !== JourneyBookingStatus::Confirmed) {
                throw JourneyBookingException::invalidTransition($locked->status, JourneyBookingStatus::Completed);
            }

            $locked->forceFill([
                'status' => JourneyBookingStatus::Completed,
                'completed_at' => now(),
                'completed_by_admin_id' => $admin->getKey(),
                'completed_driver_id' => $locked->driver_id,
                'driver_compensation_earned_amount' => $earned,
            ])->save();
        });

        $booking->refresh();

        activity('journeys')
            ->performedOn($booking)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $booking->reference,
                'completed_driver_id' => $booking->completed_driver_id,
                'driver_compensation_earned_amount' => $booking->driver_compensation_earned_amount,
                'currency' => $booking->currency,
                // Said plainly in the trail: completing a journey is not a
                // statement that anybody paid or was paid.
                'customer_collection_recorded' => $booking->isCustomerCollected(),
                'tour_guide_paid' => $booking->isTourGuidePaid(),
            ])
            ->log('journey_booking.completed');

        return $booking;
    }
}
