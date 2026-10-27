<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Models\Admin;
use App\Models\TransportationBooking;

/**
 * Marks a trip as run.
 *
 * Requires an assigned, still-active driver: somebody drove the car, and the
 * booking has to be able to name them. That driver is then frozen onto the
 * booking as `completed_driver_id` and never changes again, even if the
 * booking's own `driver_id` is later edited — a settlement months from now
 * has to pay the driver who actually did the trip.
 *
 * Completion is an operational fact and nothing more. It is NOT a record
 * that the customer paid, and it creates no driver earning here: the
 * commission snapshot columns are left for Phase 2 to write at this moment,
 * from the percentage in force at the time, so a later change to the global
 * rate cannot rewrite history.
 */
class CompleteTransportationBooking
{
    public function handle(TransportationBooking $booking, Admin $admin): TransportationBooking
    {
        $target = TransportationBookingStatus::Completed;

        if (! $booking->status->canTransitionTo($target)) {
            throw TransportationBookingException::invalidTransition($booking->status, $target);
        }

        $driver = $booking->driver;

        if ($driver === null) {
            throw TransportationBookingException::driverRequired();
        }

        if (! $driver->isAssignable()) {
            throw TransportationBookingException::driverNotAssignable($driver->name);
        }

        $previous = $booking->status;

        $booking->forceFill([
            'status' => $target,
            'completed_at' => now(),
            'completed_by_admin_id' => $admin->getKey(),
            'completed_driver_id' => $driver->getKey(),
        ])->save();

        activity('transportation')
            ->performedOn($booking)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $booking->reference,
                'from' => $previous->value,
                'to' => $target->value,
                'completed_driver_id' => $driver->getKey(),
            ])
            ->log('transportation_booking.completed');

        return $booking;
    }
}
