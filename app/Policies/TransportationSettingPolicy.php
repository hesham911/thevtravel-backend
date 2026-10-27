<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\TransportationSetting;

/**
 * Authorization for the transportation module's financial configuration.
 *
 * Its own `transportation_settings.*` family, kept out of both `settings.*`
 * and `transportation_bookings.*`. The commission percentage is not website
 * configuration and not dispatch work: it decides what every driver is paid
 * from the moment it changes, so an editor who may rename a page and a
 * dispatcher who may assign cars should neither of them hold it.
 *
 * There is exactly one row, which the migration creates and nothing deletes —
 * so there is no create and no delete here.
 */
class TransportationSettingPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('transportation_settings.view');
    }

    public function view(Admin $admin, ?TransportationSetting $setting = null): bool
    {
        return $admin->holdsPermission('transportation_settings.view');
    }

    public function update(Admin $admin, ?TransportationSetting $setting = null): bool
    {
        return $admin->holdsPermission('transportation_settings.update');
    }

    public function create(Admin $admin): bool
    {
        return false;
    }

    public function delete(Admin $admin, ?TransportationSetting $setting = null): bool
    {
        return false;
    }
}
