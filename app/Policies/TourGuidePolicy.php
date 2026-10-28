<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\TourGuide;

/**
 * Authorization for tour guides.
 *
 * A guide with booking history is never deleted: the bookings they worked
 * and the payments the company made are accounting records, and removing
 * the person they name would leave them unattributable. Deactivation is how
 * a guide stops being used, which is why `delete` asks the model before it
 * answers.
 */
class TourGuidePolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('tour_guides.view');
    }

    public function view(Admin $admin, TourGuide $guide): bool
    {
        return $admin->holdsPermission('tour_guides.view');
    }

    public function create(Admin $admin): bool
    {
        return $admin->holdsPermission('tour_guides.create');
    }

    public function update(Admin $admin, TourGuide $guide): bool
    {
        return $admin->holdsPermission('tour_guides.update');
    }

    public function delete(Admin $admin, TourGuide $guide): bool
    {
        return $admin->holdsPermission('tour_guides.delete') && ! $guide->hasBookingHistory();
    }
}
