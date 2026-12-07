<?php

namespace App\Support\Authorization;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Brings a database's permission rows up to the catalogue, additively.
 *
 * The one operation three callers share — the seeder, the `permissions:sync`
 * command and the catalogue migration — so a fresh install and an upgraded
 * one end in the same state by construction rather than by two lists being
 * kept in step by hand.
 *
 * Additive, and deliberately so:
 *
 * - a permission the catalogue names is created if it is absent, and has its
 *   labels refreshed if it is present;
 * - a permission the catalogue does NOT name is left alone. Deleting one
 *   would detach it from every role holding it, which is data loss dressed
 *   up as tidying;
 * - `super_admin` is topped up with `givePermissionTo()`, which attaches only
 *   what is missing. `syncPermissions()` appears nowhere here;
 * - every other role is untouched. Their grants are operator-owned: one made
 *   on the Permissions page stays made, and one deliberately withdrawn is not
 *   handed back. A finance permission therefore reaches `super_admin` and
 *   nobody else.
 *
 * Running it twice changes nothing the second time.
 */
class AdminPermissionSync
{
    /**
     * @return array{created: list<string>, granted_to_super_admin: list<string>}
     */
    public function run(): array
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $created = [];

        foreach (AdminPermissions::all() as $name => $labels) {
            $permission = Permission::firstOrCreate(
                ['name' => $name, 'guard_name' => AdminPermissions::GUARD],
                $labels,
            );

            if ($permission->wasRecentlyCreated) {
                $created[] = $name;
            }

            $permission->update($labels);
        }

        $granted = $this->topUpSuperAdmin();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return ['created' => $created, 'granted_to_super_admin' => $granted];
    }

    /**
     * The catalogue names this database does not hold, without writing
     * anything. What `permissions:sync --dry-run` reports, and what the
     * catalogue-consistency test asserts is empty after an upgrade.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        $present = Permission::where('guard_name', AdminPermissions::GUARD)
            ->pluck('name')
            ->all();

        return array_values(array_diff(AdminPermissions::names(), $present));
    }

    /**
     * The super admin role is defined as holding everything, so it is the one
     * role this method writes to. Returns the names it had to add, which is
     * what makes an upgrade reportable rather than silent.
     *
     * @return list<string>
     */
    private function topUpSuperAdmin(): array
    {
        $role = Role::where('name', AdminPermissions::SUPER_ADMIN)
            ->where('guard_name', AdminPermissions::GUARD)
            ->first();

        // No super admin role yet means a fresh database mid-seed; the
        // seeder creates the role and calls back here. Nothing to top up.
        if ($role === null) {
            return [];
        }

        $held = $role->permissions->pluck('name')->all();

        $missing = Permission::where('guard_name', AdminPermissions::GUARD)
            ->whereNotIn('name', $held)
            ->get();

        if ($missing->isEmpty()) {
            return [];
        }

        $role->givePermissionTo($missing);

        return $missing->pluck('name')->values()->all();
    }
}
