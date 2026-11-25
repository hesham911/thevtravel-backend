<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Models\Admin;
use App\Models\TransportationBooking;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a booking that has not run.
 *
 * Cancellation is free: no fee is recorded, no driver earning arises, and
 * nothing financial is written — which is also why a cancelled booking
 * keeps whatever price was agreed as a historical note rather than having it
 * cleared. The assigned driver is likewise left in place, so the trail still
 * shows who had been lined up.
 *
 * A reason is required. The dispatcher knows why; six weeks later nobody
 * does, and this is the only place that question gets answered.
 */
class CancelTransportationBooking
{
    public function handle(TransportationBooking $booking, Admin $admin, string $reason): TransportationBooking
    {
        return DB::transaction(function () use ($booking, $admin, $reason): TransportationBooking {
            $booking->refreshForUpdate();
            $target = TransportationBookingStatus::Cancelled;

            if (! $booking->status->canTransitionTo($target)) {
                throw TransportationBookingException::invalidTransition($booking->status, $target);
            }

            $previous = $booking->status;

            $booking->forceFill([
                'status' => $target,
                'cancelled_at' => now(),
                'cancelled_by_admin_id' => $admin->getKey(),
                'cancellation_reason' => $reason,
            ])->save();

            activity('transportation')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'from' => $previous->value,
                    'to' => $target->value,
                    'reason' => $reason,
                ])
                ->log('transportation_booking.cancelled');

            return $booking;
        });
    }
}
