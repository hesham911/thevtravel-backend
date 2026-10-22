<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\Booking;

/**
 * Authorization for call bookings.
 *
 * Deliberately NOT a subclass of ContentPolicy: a booking is a customer record
 * with a name, email and phone number, not website content, so it has its own
 * `bookings.*` family and an admin holding only `content.*` gets nothing here.
 *
 * There is no `bookings.create`. Bookings are made by visitors through the
 * public booking endpoint and the dashboard has no create page, so a create
 * permission would be unenforceable decoration.
 */
class BookingPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('bookings.view');
    }

    public function view(Admin $admin, Booking $booking): bool
    {
        return $admin->holdsPermission('bookings.view');
    }

    public function create(Admin $admin): bool
    {
        return false;
    }

    public function update(Admin $admin, Booking $booking): bool
    {
        return $admin->holdsPermission('bookings.update');
    }

    public function delete(Admin $admin, Booking $booking): bool
    {
        return $admin->holdsPermission('bookings.delete');
    }

    public function restore(Admin $admin, Booking $booking): bool
    {
        return $admin->holdsPermission('bookings.update');
    }

    public function forceDelete(Admin $admin, Booking $booking): bool
    {
        return $admin->holdsPermission('bookings.delete');
    }

    /**
     * Bulk abilities mirror the per-record methods instead of being left to
     * Filament's default, which strictAuthorization() would reject.
     */
    public function deleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('bookings.delete');
    }

    public function restoreAny(Admin $admin): bool
    {
        return $admin->holdsPermission('bookings.update');
    }

    public function forceDeleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('bookings.delete');
    }
}
