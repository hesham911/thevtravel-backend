<?php

namespace Tests\Feature\Auth\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Models\Admin;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The seeder has to be safe to re-run against a live database.
 *
 * It used to call syncPermissions() on the `admin` and `content_manager` roles,
 * which detaches everything not in the hardcoded list — so a deploy that ran the
 * seeders silently discarded whatever permission tuning had been done through
 * the Permissions page. Nothing in it detaches any more, and the two baseline
 * staff roles are only populated on the run that creates them.
 */
class RolesPermissionsSeederSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    private function reseed(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
    }

    private function role(string $name): Role
    {
        return Role::where('name', $name)->where('guard_name', 'admin')->firstOrFail();
    }

    /**
     * @return array<int, string>
     */
    private function permissionNames(string $roleName): array
    {
        return $this->role($roleName)
            ->permissions
            ->pluck('name')
            ->sort()
            ->values()
            ->all();
    }

    // ─── Nothing is destroyed ────────────────────────────────────────────────

    public function test_a_manually_granted_permission_survives_a_reseed(): void
    {
        $role = $this->role('admin');
        $role->givePermissionTo('settings.update');

        $this->reseed();

        $this->assertTrue(
            $this->role('admin')->hasPermissionTo('settings.update'),
            'A permission granted through the Permissions page must survive a reseed.',
        );
    }

    public function test_a_deliberately_removed_permission_is_not_handed_back(): void
    {
        $role = $this->role('admin');
        $this->assertTrue($role->hasPermissionTo('admins.create'));

        $role->revokePermissionTo('admins.create');

        $this->reseed();

        $this->assertFalse(
            $this->role('admin')->fresh()->hasPermissionTo('admins.create'),
            'A permission an operator deliberately removed must not be silently restored.',
        );
    }

    public function test_a_narrowed_baseline_role_keeps_its_narrowed_set(): void
    {
        $role = $this->role('content_manager');
        $role->syncPermissions(['content.view']);

        $this->reseed();

        $this->assertSame(['content.view'], $this->permissionNames('content_manager'));
    }

    public function test_a_custom_role_is_left_completely_untouched(): void
    {
        $custom = Role::create([
            'name' => 'copywriter',
            'guard_name' => 'admin',
            'display_name_en' => 'Copywriter',
            'display_name_ar' => 'كاتب',
        ]);
        $custom->givePermissionTo(['content.view', 'content.update']);

        $this->reseed();

        $this->assertSame(['content.update', 'content.view'], $this->permissionNames('copywriter'));
        $this->assertSame('Copywriter', $this->role('copywriter')->display_name_en);
    }

    public function test_no_role_is_deleted_by_a_reseed(): void
    {
        Role::create(['name' => 'copywriter', 'guard_name' => 'admin']);

        $before = Role::where('guard_name', 'admin')->pluck('name')->sort()->values()->all();

        $this->reseed();

        $this->assertSame($before, Role::where('guard_name', 'admin')->pluck('name')->sort()->values()->all());
    }

    public function test_no_permission_is_deleted_by_a_reseed(): void
    {
        $before = Permission::where('guard_name', 'admin')->pluck('name')->sort()->values()->all();

        $this->reseed();

        $this->assertSame($before, Permission::where('guard_name', 'admin')->pluck('name')->sort()->values()->all());
    }

    public function test_no_pivot_row_is_detached_by_a_reseed(): void
    {
        $this->role('admin')->givePermissionTo('settings.update');
        $this->role('content_manager')->givePermissionTo('reports.view');

        $before = DB::table('role_has_permissions')->count();

        $this->reseed();

        $this->assertGreaterThanOrEqual(
            $before,
            DB::table('role_has_permissions')->count(),
            'A reseed must never reduce the number of role/permission assignments.',
        );
    }

    public function test_admin_role_assignments_are_not_changed(): void
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('content_manager');
        $originalHash = $admin->password;

        $this->reseed();

        $admin->refresh();

        $this->assertTrue($admin->hasRole('content_manager'));
        $this->assertSame(['content_manager'], $admin->roles->pluck('name')->all());
        $this->assertSame($originalHash, $admin->password);
    }

    public function test_the_seeder_creates_no_admin_records(): void
    {
        $this->assertSame(0, Admin::query()->withTrashed()->count());

        $this->reseed();

        $this->assertSame(0, Admin::query()->withTrashed()->count());
    }

    // ─── Super Admin keeps everything ────────────────────────────────────────

    public function test_super_admin_holds_every_defined_permission(): void
    {
        $this->assertSame(
            Permission::where('guard_name', 'admin')->pluck('name')->sort()->values()->all(),
            $this->permissionNames('super_admin'),
        );
    }

    public function test_super_admin_receives_the_new_jobs_and_bookings_permissions(): void
    {
        $expected = [
            'jobs.view', 'jobs.create', 'jobs.update', 'jobs.delete',
            'bookings.view', 'bookings.update', 'bookings.delete',
        ];

        foreach ($expected as $permission) {
            $this->assertTrue(
                $this->role('super_admin')->hasPermissionTo($permission),
                "Super Admin must hold [{$permission}].",
            );
        }
    }

    public function test_super_admin_picks_up_a_future_permission_without_losing_anything(): void
    {
        $extra = Permission::create(['name' => 'future.feature', 'guard_name' => 'admin']);
        $before = $this->permissionNames('super_admin');

        $this->reseed();

        $after = $this->permissionNames('super_admin');

        $this->assertContains('future.feature', $after);

        foreach ($before as $permission) {
            $this->assertContains($permission, $after, "Super Admin lost [{$permission}] on reseed.");
        }

        $this->assertNotNull($extra->fresh());
    }

    // ─── New permissions do not leak into other roles ────────────────────────

    public function test_the_new_permissions_are_created_for_the_admin_guard(): void
    {
        foreach (['jobs.view', 'jobs.create', 'jobs.update', 'jobs.delete', 'bookings.view', 'bookings.update', 'bookings.delete'] as $name) {
            $this->assertDatabaseHas('permissions', ['name' => $name, 'guard_name' => 'admin']);
        }
    }

    public function test_permission_creation_is_idempotent(): void
    {
        $before = Permission::where('guard_name', 'admin')->count();

        $this->reseed();
        $this->reseed();

        $this->assertSame($before, Permission::where('guard_name', 'admin')->count());
    }

    public function test_the_baseline_staff_roles_do_not_receive_the_new_permissions(): void
    {
        foreach (['admin', 'content_manager'] as $roleName) {
            foreach (['jobs.view', 'bookings.view'] as $permission) {
                $this->assertFalse(
                    $this->role($roleName)->hasPermissionTo($permission),
                    "[{$roleName}] must not be handed [{$permission}] automatically.",
                );
            }
        }
    }

    public function test_there_is_no_bookings_create_permission(): void
    {
        $this->assertDatabaseMissing('permissions', ['name' => 'bookings.create', 'guard_name' => 'admin']);
    }

    public function test_every_permission_uses_the_admin_guard(): void
    {
        $this->assertSame(0, Permission::where('guard_name', '!=', 'admin')->count());
        $this->assertSame(0, Role::where('guard_name', '!=', 'admin')->count());
    }
}
