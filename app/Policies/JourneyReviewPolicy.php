<?php

namespace App\Policies;

use App\Models\Admin;
use App\Models\JourneyReview;

/**
 * Authorization for journey reviews, whoever wrote them.
 *
 * `moderate` covers every editorial decision: publishing, hiding,
 * rejecting, releasing photographs to Traveler Moments, and choosing which
 * photographs may be shown. They are one job and one permission.
 *
 * `create` is a moderator writing a review up themselves — for a journey
 * that ran before this system did, or a customer who phoned. It is the same
 * permission, because it is the same editorial judgement.
 *
 * `update` turns on WHOSE words they are, and that is the whole point of
 * the distinction. A customer's rating and comment may not be rewritten by
 * anybody: moderation decides whether they are shown, never what they say.
 * A review an administrator wrote is the company's own copy and may be
 * edited by a moderator like any other piece of editorial text.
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
        return $admin->holdsPermission('journey_reviews.moderate');
    }

    /**
     * Only an admin-written review is editable, and only by a moderator. A
     * customer's own words are never editable by anyone — see the class
     * docblock.
     */
    public function update(Admin $admin, JourneyReview $review): bool
    {
        return $review->isAdminAuthored()
            && $admin->holdsPermission('journey_reviews.moderate');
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
