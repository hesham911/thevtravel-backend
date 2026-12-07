<?php

use App\Support\Authorization\AdminPermissionSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Deliver the admin permission catalogue to a database that already exists.
 *
 * Why a migration rather than the seeder. The permission catalogue was only
 * ever written by RolesPermissionsSeeder, and a seeder is not an upgrade
 * path: `composer setup` and every deployment run `migrate --force` and never
 * `db:seed`. A permission added to the seeder therefore reached a fresh
 * install and no existing one. Two finance permissions —
 * `journey_departures.record_expenses` and `journey_bookings.pay_driver` —
 * were added in the Journey Core commit, so every database seeded before it
 * was missing them. JourneyDeparturePolicy asks for both, Admin::holdsPermission()
 * answers false for a name that does not exist, and the two actions they
 * guard — recording what a departure cost and recording that the driver was
 * paid — rendered for nobody at all, super admin included.
 *
 * This runs the same AdminPermissionSync the seeder and `permissions:sync`
 * run, so there is one definition of "complete" and it cannot drift.
 *
 * It is additive. No permission is deleted, no role but `super_admin` is
 * written to, and `givePermissionTo()` attaches only what is missing — so a
 * grant an operator made on the Permissions page survives, and one they
 * deliberately withdrew is not handed back. Running it on a database that is
 * already complete changes nothing.
 *
 * There is no down(). Dropping permission rows would detach them from every
 * role holding them, and a rollback that loses an operator's authorization
 * grid is worse than one that leaves rows in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The permission tables are created by Spatie's own migration. If a
        // database is somehow being migrated without them, there is nothing
        // to sync and failing here would be noise.
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $result = app(AdminPermissionSync::class)->run();

        // Reported so a deployment's log says what it changed, but not during
        // the test suite, which migrates a fresh database for every run and
        // would print the whole catalogue before the first assertion.
        if (app()->runningUnitTests()) {
            return;
        }

        foreach ($result['created'] as $name) {
            echo "  permissions: created {$name}\n";
        }

        foreach ($result['granted_to_super_admin'] as $name) {
            echo "  permissions: granted to super_admin {$name}\n";
        }
    }

    public function down(): void
    {
        // Deliberately empty — see the class comment.
    }
};
