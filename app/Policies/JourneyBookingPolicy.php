<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\JourneyBooking;

/**
 * Authorization for journey bookings.
 *
 * The lifecycle abilities are separate permissions rather than one
 * "update", for the same reason as transportation: agreeing what a customer
 * pays, putting a driver or a guide on a journey, and paying a guide are
 * different jobs, and the person who may take a request is not necessarily
 * the person who may move money.
 *
 * `viewFinancials` guards the money section of a booking as a whole. An
 * operator who schedules journeys has no business reading what the company
 * pays its guides, so the financials are a permission of their own rather
 * than something everyone with `view` can read.
 *
 * Each ability answers only "may this administrator do this at all".
 * Whether the booking is in a state where the move is legal is the domain
 * actions' question, and they enforce it however they are called.
 */
class JourneyBookingPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_bookings.view');
    }

    public function view(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.view');
    }

    /** Unlike transfers, an administrator may enter a booking by hand. */
    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_bookings.create');
    }

    /** Covers the administrative note and the travel date before confirmation. */
    public function update(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.update');
    }

    public function agreePrice(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.agree_price');
    }

    public function assignDriver(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.assign_driver');
    }

    public function assignTourGuide(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.assign_guide');
    }

    public function confirm(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.confirm');
    }

    public function complete(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.complete');
    }

    public function cancel(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.cancel');
    }

    /** Recording money paid out to a guide. */
    public function payTourGuide(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.pay_guide');
    }

    /** Reading the money: prices, costs, collections, margin. */
    public function viewFinancials(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.view_financials');
    }

    /** Uploading and removing the booking's own photographs. */
    public function managePhotos(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.manage_photos');
    }

    public function delete(Admin $admin, JourneyBooking $booking): bool
    {
        return $admin->holdsPermission('journey_bookings.delete');
    }
}
