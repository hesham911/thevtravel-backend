<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\JourneyPricingSetting;

/**
 * Authorization for journey pricing: the exchange rate and every journey's
 * operating costs and markup.
 *
 * Its own `journey_pricing.*` family, kept out of `content.*`,
 * `journey_bookings.*` and `journey_departures.*`. Each separation is
 * deliberate:
 *
 *  - not `content.*`, because an editor who may rewrite a journey's
 *    itinerary and photographs should not be able to change what it sells
 *    for. Those happen to live on the same Filament form; they are not the
 *    same job.
 *  - not `journey_bookings.*`, because agreeing one customer's price is a
 *    different authority from setting every future customer's.
 *  - not `journey_departures.*`, because running the vans is operations and
 *    setting the margin is commercial. The person who merges two bookings
 *    into a microbus should not thereby be able to change the markup.
 *
 * There is exactly one settings row, which the migration creates and nothing
 * deletes — so there is no create and no delete here.
 */
class JourneyPricingSettingPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_pricing.view');
    }

    public function view(Admin $admin, ?JourneyPricingSetting $setting = null): bool
    {
        return $admin->holdsPermission('journey_pricing.view');
    }

    public function update(Admin $admin, ?JourneyPricingSetting $setting = null): bool
    {
        return $admin->holdsPermission('journey_pricing.update');
    }

    public function create(Admin $admin): bool
    {
        return false;
    }

    public function delete(Admin $admin, ?JourneyPricingSetting $setting = null): bool
    {
        return false;
    }
}
