<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\DriverMonthlyStatement;

/**
 * Authorization for monthly driver statements.
 *
 * Reading a statement is `driver_settlements.view`; locking a period is its
 * own `driver_settlements.close`, because closing a financial period is a
 * decision with consequences — no further entry may be attributed to it
 * afterwards — and not something everyone who reads the figures should be
 * able to do.
 *
 * A statement is never deleted: the period either exists or it does not, and
 * deleting one would take its locked state and its notes with it.
 */
class DriverMonthlyStatementPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('driver_settlements.view');
    }

    public function view(Admin $admin, ?DriverMonthlyStatement $statement = null): bool
    {
        return $admin->holdsPermission('driver_settlements.view');
    }

    /** Opening a period for review creates its row on first use. */
    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('driver_settlements.view');
    }

    public function close(Admin $admin, ?DriverMonthlyStatement $statement = null): bool
    {
        return $admin->holdsPermission('driver_settlements.close');
    }

    public function update(Admin $admin, ?DriverMonthlyStatement $statement = null): bool
    {
        return false;
    }

    public function delete(Admin $admin, ?DriverMonthlyStatement $statement = null): bool
    {
        return false;
    }

    public function restore(Admin $admin, ?DriverMonthlyStatement $statement = null): bool
    {
        return false;
    }

    public function forceDelete(Admin $admin, ?DriverMonthlyStatement $statement = null): bool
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
