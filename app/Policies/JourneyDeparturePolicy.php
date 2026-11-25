<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\JourneyDeparture;

/**
 * Authorization for operational departures.
 *
 * Its own `journey_departures.*` family, deliberately separate from
 * `journey_pricing.*`: merging two bookings into one microbus is dispatch
 * work, and it must not carry the authority to change what journeys sell
 * for. A dispatcher holds this; they do not hold the markup.
 *
 * `assign` is split from `update` because they are different
 * responsibilities. Moving a customer's booking onto or off a van changes
 * who travels with whom; recording what the van cost and closing the
 * departure is an accounting act on the same row.
 *
 * Nothing here grants a view of customer money. Departure revenue is read
 * from the bookings, and the screens that show it check
 * `journey_bookings.view_financials` for themselves.
 */
class JourneyDeparturePolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_departures.view');
    }

    public function view(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_departures.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_departures.create');
    }

    public function update(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_departures.update');
    }

    /** Putting a customer's booking onto a van, or taking it off. */
    public function assign(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_departures.assign');
    }

    /**
     * Deleting a departure is not offered. Cancelling it keeps the record of
     * which van was arranged and which bookings were on it, which is what an
     * operations question months later actually needs.
     */
    public function delete(Admin $admin, JourneyDeparture $departure): bool
    {
        return false;
    }
}
