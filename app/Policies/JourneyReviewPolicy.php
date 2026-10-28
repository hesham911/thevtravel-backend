<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\JourneyReview;

/**
 * Authorization for customer reviews.
 *
 * `moderate` covers every editorial decision: publishing, hiding,
 * rejecting, and choosing which photographs may be shown. They are one job
 * and one permission.
 *
 * There is no `update`: the rating and the comment are the customer's own
 * words and nothing in the application may rewrite them.
 */
class JourneyReviewPolicy
{
    public function viewAny(Admin $admin): bool
    {
        return $admin->holdsPermission('journey_reviews.view');
    }

    public function view(Admin $admin, JourneyReview $review): bool
    {
        return $admin->holdsPermission('journey_reviews.view');
    }

    public function create(Admin $admin): bool
    {
        return false;
    }

    public function update(Admin $admin, JourneyReview $review): bool
    {
        return false;
    }

    public function moderate(Admin $admin, JourneyReview $review): bool
    {
        return $admin->holdsPermission('journey_reviews.moderate');
    }

    public function delete(Admin $admin, JourneyReview $review): bool
    {
        return $admin->holdsPermission('journey_reviews.delete');
    }
}
