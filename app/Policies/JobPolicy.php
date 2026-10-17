<?php

namespace App\Policies;

use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;

/**
 * Authorization for the recruiting area: job postings and the applications
 * submitted against them.
 *
 * Deliberately NOT a subclass of ContentPolicy. Recruiting data is a different
 * audience from website content — an applicant's record carries personal data
 * that a copywriter editing service pages has no reason to open — so it has its
 * own `jobs.*` family and an admin holding only `content.*` gets nothing here.
 *
 * Both JobPosting and JobApplication share this one family: an application only
 * exists against a posting, and the same recruiting function handles both.
 * Nothing in the current code or data model separates those two audiences, so a
 * second permission family would add configuration without adding control.
 */
class JobPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('jobs.view');
    }

    public function view(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('jobs.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('jobs.create');
    }

    public function update(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('jobs.update');
    }

    public function delete(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('jobs.delete');
    }

    public function restore(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('jobs.update');
    }

    public function forceDelete(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('jobs.delete');
    }

    /**
     * Bulk abilities. Filament resolves the *BulkAction classes against these
     * rather than the per-record methods, so they must carry the same
     * permission — otherwise selecting rows would bypass the per-record check.
     */
    public function deleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('jobs.delete');
    }

    public function restoreAny(Admin $admin): bool
    {
        return $admin->holdsPermission('jobs.update');
    }

    public function forceDeleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('jobs.delete');
    }
}
