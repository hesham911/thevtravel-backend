<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\TransportationBooking;

/**
 * Authorization for transportation bookings.
 *
 * The lifecycle abilities are separate permissions rather than one
 * "update": agreeing a price, putting a driver on a job and writing a trip
 * off as cancelled are different jobs in a dispatch office, and an operator
 * who may pick up a request and assign a car is not necessarily the person
 * who may agree what the customer pays.
 *
 * Each of these answers only "may this administrator do this at all". Whether
 * the booking is in a state where the move is legal is the domain actions'
 * question, and they enforce it however they are called.
 *
 * There is no `create`: bookings arrive through the public endpoint and the
 * dashboard has no create page, so a create permission would be
 * unenforceable decoration.
 */
class TransportationBookingPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_bookings.view');
    }

    public function view(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.view');
    }

    public function create(Admin $admin): bool
    {
        return false;
    }

    /** Covers the administrative note, the only free-text field staff own. */
    public function update(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.update');
    }

    public function review(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.review');
    }

    public function confirm(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.confirm');
    }

    public function assignDriver(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.assign_driver');
    }

    public function complete(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.complete');
    }

    public function cancel(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.cancel');
    }

    public function delete(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.delete');
    }

    public function restore(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.update');
    }

    public function forceDelete(Admin $admin, TransportationBooking $booking): bool
    {
        return $admin->holdsPermission('transportation_bookings.delete');
    }

    /**
     * Bulk abilities mirror the per-record methods instead of being left to
     * Filament's default, which strictAuthorization() would reject.
     */
    public function deleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_bookings.delete');
    }

    public function restoreAny(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_bookings.update');
    }

    public function forceDeleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_bookings.delete');
    }
}
