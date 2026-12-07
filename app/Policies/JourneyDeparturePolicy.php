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
     * Putting a driver on the departure and agreeing their fixed fee.
     *
     * The same permissions the booking screens used, deliberately: the
     * operation moved, not who in the company is allowed to arrange it, so
     * nobody silently gains or loses an ability in this change.
     */
    public function assignDriver(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_bookings.assign_driver');
    }

    /** Putting a guide on the departure and agreeing their lump sum. */
    public function assignTourGuide(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_bookings.assign_guide');
    }

    /** Recording that the company paid the guide for this departure. */
    public function payTourGuide(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_bookings.pay_guide');
    }

    /**
     * Recording that the company paid the driver the agreed EGP
     * transportation fee.
     *
     * Its own permission rather than the guide's: the two settle different
     * obligations to different people, and whoever may release money to a
     * guide does not automatically decide what leaves the account for a
     * driver.
     */
    public function payDriver(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_bookings.pay_driver');
    }

    /**
     * Recording what the operation really cost, line by line.
     *
     * Separate from `update`, which arranges the van. These figures are what
     * a margin report is built from, and stating them is an accounting act
     * rather than a dispatch one.
     */
    public function recordExpenses(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_departures.record_expenses');
    }

    /** Declaring that the departure ran, which freezes the driver's earning. */
    public function complete(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_bookings.complete');
    }

    /** Reading the operation's money: agreed fees, actual costs, margin. */
    public function viewFinancials(Admin $admin, JourneyDeparture $departure): bool
    {
        return $admin->holdsPermission('journey_bookings.view_financials');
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
