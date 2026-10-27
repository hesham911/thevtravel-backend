<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\TransportationCustomerCollection;

/**
 * Authorization for customer-payment records.
 *
 * Its own `transportation_collections.*` family rather than part of
 * `transportation_bookings.*`: recording that cash changed hands is an
 * accounting act, and the dispatcher who assigns cars is not necessarily the
 * person trusted to say money was received.
 *
 * There is no update and no delete, by anybody. A collection is immutable
 * once posted — a correction is a refund entry against it, which keeps the
 * original liability on the books. The abilities Filament would otherwise
 * resolve by default are answered false here rather than left missing, which
 * strictAuthorization() would reject.
 *
 * Each ability takes the record optionally so the same method answers both a
 * per-record check and the class-level check the domain actions make before
 * they post anything.
 */
class TransportationCustomerCollectionPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_collections.view');
    }

    public function view(Admin $admin, ?TransportationCustomerCollection $collection = null): bool
    {
        return $admin->holdsPermission('transportation_collections.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_collections.create');
    }

    /** Recording a refund or correction against an existing collection. */
    public function refund(Admin $admin, ?TransportationCustomerCollection $collection = null): bool
    {
        return $admin->holdsPermission('transportation_collections.refund');
    }

    public function update(Admin $admin, ?TransportationCustomerCollection $collection = null): bool
    {
        return false;
    }

    public function delete(Admin $admin, ?TransportationCustomerCollection $collection = null): bool
    {
        return false;
    }

    public function restore(Admin $admin, ?TransportationCustomerCollection $collection = null): bool
    {
        return false;
    }

    public function forceDelete(Admin $admin, ?TransportationCustomerCollection $collection = null): bool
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
