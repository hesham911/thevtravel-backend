<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Models\Admin;
use App\Models\TransportationBooking;
use Illuminate\Support\Facades\DB;

/**
 * Takes a pending request off the queue and marks it as being looked at.
 *
 * Nothing about the trip changes — this only tells the rest of the team that
 * somebody has picked the request up, which is why it needs no agreed price
 * and no driver.
 */
class MoveTransportationBookingIntoReview
{
    public function handle(TransportationBooking $booking, Admin $admin): TransportationBooking
    {
        return DB::transaction(function () use ($booking, $admin): TransportationBooking {
            $booking->refreshForUpdate();
            $target = TransportationBookingStatus::InReview;

            if (! $booking->status->canTransitionTo($target)) {
                throw TransportationBookingException::invalidTransition($booking->status, $target);
            }

            $previous = $booking->status;

            $booking->forceFill([
                'status' => $target,
                'in_review_at' => now(),
                'reviewed_by_admin_id' => $admin->getKey(),
            ])->save();

            activity('transportation')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'from' => $previous->value,
                    'to' => $target->value,
                ])
                ->log('transportation_booking.in_review');

            return $booking;
        });
    }
}
