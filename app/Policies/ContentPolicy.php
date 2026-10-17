<?php

namespace App\Policies;

use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;

class ContentPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('content.view');
    }

    public function view(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('content.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('content.create');
    }

    public function update(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('content.update');
    }

    public function delete(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('content.delete');
    }

    public function restore(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('content.update');
    }

    public function forceDelete(Admin $admin, Model $model): bool
    {
        return $admin->holdsPermission('content.delete');
    }

    /**
     * Bulk abilities. Filament resolves DeleteBulkAction / ForceDeleteBulkAction
     * / RestoreBulkAction against these `*Any` methods rather than the
     * per-record ones, so they must carry the same permission as their
     * single-record counterparts — otherwise selecting rows in the table would
     * be a way around the per-record check.
     */
    public function deleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('content.delete');
    }

    public function restoreAny(Admin $admin): bool
    {
        return $admin->holdsPermission('content.update');
    }

    public function forceDeleteAny(Admin $admin): bool
    {
        return $admin->holdsPermission('content.delete');
    }
}
