<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\DriverSettlementEntry;

/**
 * Authorization for offsets and commission payments.
 *
 * `driver_settlements.settle` covers posting them, and
 * `driver_settlements.reverse` covers undoing one — the same split as on the
 * handover ledger and for the same reason.
 *
 * Append-only: no update, no delete, for anyone.
 */
class DriverSettlementEntryPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('driver_settlements.view');
    }

    public function view(Admin $admin, ?DriverSettlementEntry $entry = null): bool
    {
        return $admin->holdsPermission('driver_settlements.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('driver_settlements.settle');
    }

    public function reverse(Admin $admin, ?DriverSettlementEntry $entry = null): bool
    {
        return $admin->holdsPermission('driver_settlements.reverse');
    }

    public function update(Admin $admin, ?DriverSettlementEntry $entry = null): bool
    {
        return false;
    }

    public function delete(Admin $admin, ?DriverSettlementEntry $entry = null): bool
    {
        return false;
    }

    public function restore(Admin $admin, ?DriverSettlementEntry $entry = null): bool
    {
        return false;
    }

    public function forceDelete(Admin $admin, ?DriverSettlementEntry $entry = null): bool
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
