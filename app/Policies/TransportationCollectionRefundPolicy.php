<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\TransportationCollectionRefund;

/**
 * Authorization for refund and correction entries.
 *
 * Reading them follows `transportation_collections.view` — a refund is part
 * of the collection's story and belongs to whoever may read the collection.
 * Creating one is `transportation_collections.refund`, which the refund
 * action checks against the collection it is posted against; there is no
 * class-level create here because a refund only ever exists for a
 * particular collection.
 *
 * Append-only: nothing updates or deletes a refund entry. The correction for
 * a wrong refund is another entry, not an edit.
 */
class TransportationCollectionRefundPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_collections.view');
    }

    public function view(Admin $admin, ?TransportationCollectionRefund $refund = null): bool
    {
        return $admin->holdsPermission('transportation_collections.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_collections.refund');
    }

    public function update(Admin $admin, ?TransportationCollectionRefund $refund = null): bool
    {
        return false;
    }

    public function delete(Admin $admin, ?TransportationCollectionRefund $refund = null): bool
    {
        return false;
    }

    public function restore(Admin $admin, ?TransportationCollectionRefund $refund = null): bool
    {
        return false;
    }

    public function forceDelete(Admin $admin, ?TransportationCollectionRefund $refund = null): bool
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
