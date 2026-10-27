<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\DriverCashHandover;

/**
 * Authorization for the cash-handover ledger.
 *
 * Posting a handover and reversing one are separate permissions: receiving
 * cash is routine counter work, while reversing an entry rewrites what the
 * books say a driver owes and belongs to whoever is accountable for the
 * account.
 *
 * Nothing may be updated or deleted, ever — the ledger is append-only, and a
 * mistake is corrected by a reversal that leaves both the error and the
 * correction on the record.
 */
class DriverCashHandoverPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('driver_settlements.view');
    }

    public function view(Admin $admin, ?DriverCashHandover $handover = null): bool
    {
        return $admin->holdsPermission('driver_settlements.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('driver_settlements.handover');
    }

    public function reverse(Admin $admin, ?DriverCashHandover $handover = null): bool
    {
        return $admin->holdsPermission('driver_settlements.reverse');
    }

    public function update(Admin $admin, ?DriverCashHandover $handover = null): bool
    {
        return false;
    }

    public function delete(Admin $admin, ?DriverCashHandover $handover = null): bool
    {
        return false;
    }

    public function restore(Admin $admin, ?DriverCashHandover $handover = null): bool
    {
        return false;
    }

    public function forceDelete(Admin $admin, ?DriverCashHandover $handover = null): bool
    {
        return false;
    }

    public function deleteAny(Admin $admin): bool
    {
        return false;
    }

    public function restoreAny(Admin $admin): bool
    {
        return false;
    }

    public function forceDeleteAny(Admin $admin): bool
    {
        return false;
    }
}
