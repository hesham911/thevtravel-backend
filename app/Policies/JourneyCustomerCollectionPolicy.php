<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\JourneyCustomerCollection;

/**
 * Authorization for journey cash collections.
 *
 * There is no `update` and no `delete`: a collection is the evidence that a
 * driver is holding the company's money, and evidence is not edited away. A
 * mistaken entry is corrected by a separate recorded entry, which keeps the
 * original visible in reporting.
 */
class JourneyCustomerCollectionPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_finance.view');
    }

    public function view(Admin $admin, JourneyCustomerCollection $collection): bool
    {
        return $admin->holdsPermission('journey_finance.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_finance.record_collection');
    }

    public function update(Admin $admin, JourneyCustomerCollection $collection): bool
    {
        return false;
    }

    public function delete(Admin $admin, JourneyCustomerCollection $collection): bool
    {
        return false;
    }
}
