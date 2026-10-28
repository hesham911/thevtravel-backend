<?php

namespace Tests\Feature\Journeys\Concerns;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Models\Admin;
use App\Models\Journey;
use Database\Seeders\RolesPermissionsSeeder;

/**
 * Shared setup for the journey booking tests.
 *
 * The actions check authorization themselves, so every test needs a real
 * administrator holding real permissions — which means the permission
 * seeder has to have run. That, plus "a published journey with a price",
 * is all this trait provides; the scenarios and the assertions stay in each
 * test class where they can be read.
 */
trait RecordsJourneyBookings
{
    private ?Admin $journeyAdmin = null;

    private function seedPermissions(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
    }

    /**
     * An administrator holding every journey permission — the normal
     * operator in these tests.
     *
     * @param  array<int, string>|null  $permissions
     */
    private function journeyAdmin(?array $permissions = null): Admin
    {
        if ($permissions === null && $this->journeyAdmin !== null) {
            return $this->journeyAdmin;
        }

        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
        ]);

        $admin->givePermissionTo($permissions ?? [
            'journey_bookings.view',
            'journey_bookings.create',
            'journey_bookings.update',
            'journey_bookings.agree_price',
            'journey_bookings.assign_driver',
            'journey_bookings.assign_guide',
            'journey_bookings.confirm',
            'journey_bookings.complete',
            'journey_bookings.cancel',
            'journey_bookings.pay_guide',
            'journey_bookings.view_financials',
            'journey_bookings.manage_photos',
            'journey_finance.view',
            'journey_finance.record_collection',
            'journey_reviews.view',
            'journey_reviews.moderate',
            'driver_settlements.view',
            'driver_settlements.handover',
        ]);

        if ($permissions === null) {
            $this->journeyAdmin = $admin;
        }

        return $admin;
    }

    /** An administrator holding only the permissions named. */
    private function adminWith(string ...$permissions): Admin
    {
        return $this->journeyAdmin($permissions);
    }

    /** A published journey priced at one adult fare. */
    private function publishedJourney(?string $adultPrice = '3200.00', string $currency = 'USD'): Journey
    {
        return Journey::factory()->create([
            'status' => ContentStatus::Published,
            'base_adult_price' => $adultPrice,
            'currency' => $currency,
        ]);
    }
}
