<?php

namespace Database\Seeders;

use App\Support\Authorization\AdminPermissions;
use App\Support\Authorization\AdminPermissionSync;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The roles a fresh installation starts with.
 *
 * The permission catalogue itself is no longer written out here: it lives in
 * App\Support\Authorization\AdminPermissions and is applied by
 * AdminPermissionSync, which the catalogue migration and the
 * `permissions:sync` command also call. A seeder alone could never be the
 * delivery mechanism, because `composer setup` and every deployment run
 * `migrate` and not `db:seed` — which is exactly how two finance permissions
 * came to be declared in code and absent from every existing database.
 */
class RolesPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $sync = app(AdminPermissionSync::class);

        // First pass: the permission rows must exist before any role can be
        // granted them. On a fresh database there is no super admin yet, so
        // this pass only creates permissions.
        $sync->run();

        $this->role(
            AdminPermissions::SUPER_ADMIN,
            ['display_name_ar' => 'مدير عام', 'display_name_en' => 'Super Admin'],
        );

        $baselines = AdminPermissions::roleBaselines();

        // The two baseline staff roles are seeded ONLY when this run created
        // them. On an existing database their permission sets are left exactly
        // as they are, because by then they are operator-owned: a permission
        // granted through the Permissions page stays granted, and — just as
        // important — one deliberately taken away is not silently handed back.
        if ($this->role('admin', ['display_name_ar' => 'مدير', 'display_name_en' => 'Admin'])) {
            Role::where('name', 'admin')->where('guard_name', AdminPermissions::GUARD)
                ->first()?->givePermissionTo($baselines['admin']);
        }

        if ($this->role('content_manager', ['display_name_ar' => 'مشرف محتوى', 'display_name_en' => 'Content Manager'])) {
            Role::where('name', 'content_manager')->where('guard_name', AdminPermissions::GUARD)
                ->first()?->givePermissionTo($baselines['content_manager']);
        }

        // Second pass: the super admin role exists now, so this is the one
        // that tops it up. Additive — see AdminPermissionSync.
        $sync->run();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Finds or creates a role and refreshes its display names, reporting
     * whether this run created it. Only the labels are ever overwritten — the
     * role's permissions are never touched here.
     *
     * @param  array{display_name_ar: string, display_name_en: string}  $displayNames
     */
    private function role(string $name, array $displayNames): bool
    {
        $role = Role::firstOrCreate(
            ['name' => $name, 'guard_name' => AdminPermissions::GUARD],
            $displayNames
        );

        $wasCreated = $role->wasRecentlyCreated;

        $role->update($displayNames);

        return $wasCreated;
    }
}
