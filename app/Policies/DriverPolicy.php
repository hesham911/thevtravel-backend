<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\Driver;

/**
 * Authorization for the driver roster.
 *
 * Its own `drivers.*` family rather than `content.*`: a driver record holds
 * a person's phone number and the plate of the car they drive, which is
 * operational data, not website copy, and should not open to an editor whose
 * job is writing pages.
 *
 * Deletion is the one ability with a rule beyond permissions — see delete().
 */
class DriverPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('drivers.view');
    }

    public function view(Admin $admin, Driver $driver): bool
    {
        return $admin->holdsPermission('drivers.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('drivers.create');
    }

    public function update(Admin $admin, Driver $driver): bool
    {
        return $admin->holdsPermission('drivers.update');
    }

    /**
     * A driver who has ever appeared on a booking is never deleted, by
     * anybody. Those bookings — and the settlements that will later be built
     * from them — have to keep naming the driver who ran the trip, and a
     * soft delete would still take the row out of every list the dispatcher
     * and the accountant read. Deactivating the driver is what "stop using
     * this driver" means here, and it leaves history intact.
     */
    public function delete(Admin $admin, Driver $driver): bool
    {
        return $admin->holdsPermission('drivers.delete') && ! $driver->hasBookingHistory();
    }

    public function restore(Admin $admin, Driver $driver): bool
    {
        return $admin->holdsPermission('drivers.update');
    }

    public function forceDelete(Admin $admin, Driver $driver): bool
    {
        return $admin->holdsPermission('drivers.delete') && ! $driver->hasBookingHistory();
    }

    /**
     * Bulk abilities. Filament resolves the bulk actions against these rather
     * than the per-record methods, and strictAuthorization() rejects a
     * missing one. Bulk deletion is refused outright: the per-record rule
     * depends on each driver's own history, which a single answer for a whole
     * selection cannot express.
     */
    public function deleteAny(Admin $admin): bool
    {
        return false;
    }

    public function restoreAny(Admin $admin): bool
    {
        return $admin->holdsPermission('drivers.update');
    }

    public function forceDeleteAny(Admin $admin): bool
    {
        return false;
    }
}
