<?php

namespace App\Policies;

use App\Models\Admin;

class JobApplicationPolicy extends JobPolicy
{
    /**
     * Applications arrive through the public careers endpoint, never from the
     * dashboard — JobApplicationResource has no create page. Denying it here
     * keeps `jobs.create` meaning "may publish a job posting" rather than
     * silently also meaning "may fabricate an application".
     */
    public function create(Admin $admin): bool
    {
        return false;
    }
}
