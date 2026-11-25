<?php

namespace App\Actions\Transportation;

use App\Exceptions\Transportation\TransportationBookingException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationBookingAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Puts a driver on a booking, or moves the booking to a different driver.
 *
 * Only two things are refused, and neither is a matter of judgement: an
 * inactive driver, and a booking that is already completed or cancelled.
 * Everything else — a car with too few seats, a job that overlaps another
 * one — is surfaced as a warning where the dispatcher chooses the driver
 * (see DriverSchedulingContext) and left to them, because the system cannot
 * know that two jobs twenty minutes apart are in the same hotel driveway.
 *
 * Assignment is independent of confirmation in both directions: a booking
 * can be confirmed and stay unassigned, and a driver can be pencilled in
 * before the price is agreed.
 *
 * The booking row only ever holds the current driver, so each change is
 * written to the append-only assignment history in the same transaction —
 * otherwise a reassignment would erase the only record of who was on the
 * trip before.
 */
class AssignDriverToBooking
{
    public function handle(
        TransportationBooking $booking,
        ?Driver $driver,
        Admin $admin,
    ): TransportationBooking {
        return DB::transaction(function () use ($booking, $driver, $admin): TransportationBooking {
            $booking->refreshForUpdate();
            if ($booking->isFinalised()) {
                throw TransportationBookingException::bookingFinalised();
            }

            if ($driver !== null && ! $driver->isAssignable()) {
                throw TransportationBookingException::driverNotAssignable($driver->name);
            }

            $previousDriverId = $booking->driver_id;
            $newDriverId = $driver?->getKey();

            $booking->forceFill(['driver_id' => $newDriverId])->save();

            TransportationBookingAssignment::create([
                'transportation_booking_id' => $booking->getKey(),
                'previous_driver_id' => $previousDriverId,
                'new_driver_id' => $newDriverId,
                'assigned_by_admin_id' => $admin->getKey(),
            ]);

            activity('transportation')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'previous_driver_id' => $previousDriverId,
                    'new_driver_id' => $newDriverId,
                ])
                ->log($previousDriverId === null
                    ? 'transportation_booking.driver_assigned'
                    : 'transportation_booking.driver_reassigned');

            return $booking->refresh();
        });
    }
}
