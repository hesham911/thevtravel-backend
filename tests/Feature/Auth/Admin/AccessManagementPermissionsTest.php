<?php

namespace Tests\Feature\Auth\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Pages\AccessManagementPage;
use App\Models\Admin;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Authorization on the Permissions page.
 *
 * The page used to have no canAccess() at all, which let any active admin open
 * /permissions and create roles, grant permissions and edit admin accounts.
 * Each case here pins one half of the fix: the button is hidden AND the handler
 * refuses, so hiding is never the only thing standing in the way.
 */
class AccessManagementPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * @param  array<int, string>  $permissions
     */
    private function adminWith(array $permissions, AdminType $type = AdminType::Admin): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => $type,
            'password' => Hash::make('password'),
        ]);

        if ($permissions !== []) {
            $admin->givePermissionTo($permissions);
        }

        return $admin;
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    // ─── Page access ─────────────────────────────────────────────────────────

    public function test_an_admin_with_no_permissions_cannot_access_the_page(): void
    {
        $this->actingAs($this->adminWith([]), 'admin');

        $this->assertFalse(AccessManagementPage::canAccess());
    }

    public function test_an_admin_with_unrelated_permissions_cannot_access_the_page(): void
    {
        $this->actingAs($this->adminWith(['content.view', 'settings.view']), 'admin');

        $this->assertFalse(AccessManagementPage::canAccess());
    }

    public function test_a_zero_permission_admin_gets_403_from_the_direct_url(): void
    {
        $this->actingAs($this->adminWith([]), 'admin')
            ->get(route('filament.admin.pages.permissions'))
            ->assertForbidden();
    }

    public function test_roles_view_alone_grants_page_access(): void
    {
        $this->actingAs($this->adminWith(['roles.view']), 'admin');

        $this->assertTrue(AccessManagementPage::canAccess());
    }

    public function test_admins_view_alone_grants_page_access(): void
    {
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        $this->assertTrue(AccessManagementPage::canAccess());
    }

    public function test_the_page_is_absent_from_the_sidebar_without_either_permission(): void
    {
        $this->actingAs($this->adminWith(['content.view']), 'admin')
            ->get(route('filament.admin.pages.dashboard'))
            ->assertOk()
            ->assertDontSee(__('admin.access_management.navigation_label'));
    }

    public function test_the_page_appears_in_the_sidebar_with_roles_view(): void
    {
        $this->actingAs($this->adminWith(['roles.view']), 'admin')
            ->get(route('filament.admin.pages.dashboard'))
            ->assertOk()
            ->assertSee(__('admin.access_management.navigation_label'));
    }

    // ─── Section visibility ──────────────────────────────────────────────────

    public function test_a_roles_view_only_admin_sees_roles_but_not_the_admins_table(): void
    {
        $this->actingAs($this->adminWith(['roles.view']), 'admin');

        $page = Livewire::test(AccessManagementPage::class)->instance();

        $this->assertTrue($page->canViewRoles());
        $this->assertFalse($page->canViewAdmins());
        $this->assertTrue($page->getRoles()->isNotEmpty());
    }

    public function test_an_admins_view_only_admin_cannot_read_the_role_list(): void
    {
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        $page = Livewire::test(AccessManagementPage::class)->instance();

        $this->assertFalse($page->canViewRoles());
        $this->assertTrue($page->getRoles()->isEmpty());
    }

    public function test_the_admins_table_returns_no_rows_without_admins_view(): void
    {
        $other = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['roles.view']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_the_admins_table_lists_rows_with_admins_view(): void
    {
        $other = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertCanSeeTableRecords([$other]);
    }

    // ─── Role mutations ──────────────────────────────────────────────────────

    public function test_roles_view_only_admin_cannot_create_a_role(): void
    {
        $this->actingAs($this->adminWith(['roles.view']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertActionHidden('createRole');
    }

    public function test_roles_create_reveals_the_create_role_action(): void
    {
        $this->actingAs($this->adminWith(['roles.view', 'roles.create']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertActionVisible('createRole');
    }

    public function test_a_crafted_create_role_call_is_refused_without_roles_create(): void
    {
        $this->actingAs($this->adminWith(['roles.view']), 'admin');

        $page = $this->page();

        $this->forceCall($page->createRoleAction(), [
            'data' => [
                'display_name_ar' => 'دور مزيف',
                'display_name_en' => 'Forged Role',
                'permissions' => ['content.view'],
            ],
        ]);

        $this->assertDatabaseMissing('roles', ['display_name_en' => 'Forged Role']);
    }

    public function test_roles_create_can_actually_create_a_role(): void
    {
        $this->actingAs($this->adminWith(['roles.view', 'roles.create']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->callAction('createRole', [
                'display_name_ar' => 'محرر',
                'display_name_en' => 'Editor',
                'permissions' => ['content.view'],
            ]);

        $this->assertDatabaseHas('roles', ['display_name_en' => 'Editor', 'guard_name' => 'admin']);
    }

    public function test_a_crafted_edit_role_call_is_refused_without_roles_update(): void
    {
        $role = Role::where('name', 'content_manager')->firstOrFail();
        $this->actingAs($this->adminWith(['roles.view']), 'admin');

        $this->forceCall($this->page()->editRoleAction(), [
            'data' => [
                'display_name_ar' => 'مُخترق',
                'display_name_en' => 'Hijacked',
                'permissions' => ['content.view'],
            ],
            'arguments' => ['roleId' => $role->id],
        ]);

        $this->assertDatabaseHas('roles', ['id' => $role->id, 'display_name_en' => 'Content Manager']);
    }

    public function test_roles_update_can_actually_edit_a_role(): void
    {
        $role = Role::where('name', 'content_manager')->firstOrFail();
        $this->actingAs($this->adminWith(['roles.view', 'roles.update']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->callAction('editRole', arguments: ['roleId' => $role->id], data: [
                'display_name_ar' => 'مشرف محتوى',
                'display_name_en' => 'Content Lead',
                'permissions' => ['content.view'],
            ]);

        $this->assertDatabaseHas('roles', ['id' => $role->id, 'display_name_en' => 'Content Lead']);
    }

    public function test_a_crafted_delete_role_call_is_refused_without_roles_delete(): void
    {
        $role = Role::create(['name' => 'disposable', 'guard_name' => 'admin']);
        $this->actingAs($this->adminWith(['roles.view']), 'admin');

        $this->forceCall($this->page()->deleteRoleAction(), [
            'arguments' => ['roleId' => $role->id],
        ]);

        $this->assertDatabaseHas('roles', ['id' => $role->id]);
    }

    public function test_roles_delete_can_actually_delete_an_unused_role(): void
    {
        $role = Role::create(['name' => 'disposable', 'guard_name' => 'admin']);
        $this->actingAs($this->adminWith(['roles.view', 'roles.delete']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->callAction('deleteRole', arguments: ['roleId' => $role->id]);

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
    }

    // ─── Admin mutations ─────────────────────────────────────────────────────

    public function test_admins_view_only_admin_cannot_create_an_admin(): void
    {
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertActionHidden('createAdmin');
    }

    public function test_a_crafted_create_admin_call_is_refused_without_admins_create(): void
    {
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        $this->forceCall($this->page()->createAdminAction(), [
            'data' => [
                'name' => 'Forged',
                'email' => 'forged@example.test',
                'password' => 'password123',
                'type' => AdminType::Admin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'content_manager',
            ],
        ]);

        $this->assertDatabaseMissing('admins', ['email' => 'forged@example.test']);
    }

    public function test_admins_create_can_actually_create_an_admin(): void
    {
        $this->actingAs($this->adminWith(['admins.view', 'admins.create']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->callAction('createAdmin', [
                'name' => 'Legit',
                'email' => 'legit@example.test',
                'password' => 'password123',
                'password_confirmation' => 'password123',
                'type' => AdminType::Admin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'content_manager',
            ]);

        $this->assertDatabaseHas('admins', ['email' => 'legit@example.test']);
    }

    public function test_a_crafted_edit_admin_call_is_refused_without_admins_update(): void
    {
        $target = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        $this->forceTableCall('editAdmin', $target, [
            'data' => [
                'name' => 'Renamed By Attacker',
                'email' => $target->email,
                'type' => AdminType::Admin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'content_manager',
            ],
        ]);

        $this->assertDatabaseHas('admins', ['id' => $target->id, 'name' => $target->name]);
    }

    public function test_admins_update_can_actually_edit_an_admin(): void
    {
        $target = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view', 'admins.update']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->callTableAction('editAdmin', record: $target, data: [
                'name' => 'Renamed Properly',
                'email' => $target->email,
                'type' => AdminType::Admin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'content_manager',
            ]);

        $this->assertDatabaseHas('admins', ['id' => $target->id, 'name' => 'Renamed Properly']);
    }

    public function test_toggle_status_is_hidden_and_refused_without_admins_update(): void
    {
        $target = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertTableActionHidden('toggleStatus', record: $target);

        $this->forceTableCall('toggleStatus', $target);

        $this->assertSame(AccountStatus::Active, $target->fresh()->status);
    }

    public function test_admins_update_can_toggle_status(): void
    {
        $target = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view', 'admins.update']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->callTableAction('toggleStatus', record: $target);

        $this->assertSame(AccountStatus::Suspended, $target->fresh()->status);
    }

    public function test_a_crafted_delete_admin_call_is_refused_without_admins_delete(): void
    {
        $target = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertTableActionHidden('deleteAdmin', record: $target);

        $this->forceTableCall('deleteAdmin', $target);

        $this->assertNotSoftDeleted($target);
    }

    public function test_admins_delete_can_actually_delete_an_admin(): void
    {
        $target = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view', 'admins.delete']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->callTableAction('deleteAdmin', record: $target);

        $this->assertSoftDeleted($target);
    }

    // ─── Super Admin escalation ──────────────────────────────────────────────

    public function test_a_normal_admin_is_not_offered_the_super_admin_role(): void
    {
        $this->actingAs($this->adminWith(['admins.view', 'admins.create', 'roles.view']), 'admin');

        $options = $this->rolesOptions();

        $this->assertArrayNotHasKey('super_admin', $options);
        $this->assertArrayHasKey('content_manager', $options);
    }

    public function test_the_real_super_admin_is_offered_the_super_admin_role(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $this->assertArrayHasKey('super_admin', $this->rolesOptions());
    }

    public function test_a_normal_admin_cannot_assign_the_super_admin_role_to_another_account(): void
    {
        $target = $this->adminWith(['content.view']);
        $this->actingAs($this->adminWith(['admins.view', 'admins.update']), 'admin');

        $this->forceTableCall('editAdmin', $target, [
            'data' => [
                'name' => $target->name,
                'email' => $target->email,
                'type' => AdminType::Admin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'super_admin',
            ],
        ]);

        $this->assertFalse($target->fresh()->hasRole('super_admin'));
    }

    public function test_a_normal_admin_cannot_grant_itself_the_super_admin_role(): void
    {
        $actor = $this->adminWith(['admins.view', 'admins.update']);
        $this->actingAs($actor, 'admin');

        $this->forceTableCall('editAdmin', $actor, [
            'data' => [
                'name' => $actor->name,
                'email' => $actor->email,
                'type' => AdminType::Admin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'super_admin',
            ],
        ]);

        $this->assertFalse($actor->fresh()->hasRole('super_admin'));
    }

    public function test_a_normal_admin_cannot_create_a_super_admin_account(): void
    {
        $this->actingAs($this->adminWith(['admins.view', 'admins.create']), 'admin');

        $this->forceCall($this->page()->createAdminAction(), [
            'data' => [
                'name' => 'Escalated',
                'email' => 'escalated@example.test',
                'password' => 'password123',
                'type' => AdminType::SuperAdmin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'content_manager',
            ],
        ]);

        $this->assertDatabaseMissing('admins', ['email' => 'escalated@example.test']);
    }

    public function test_a_normal_admin_cannot_edit_the_super_admin_role_itself(): void
    {
        $role = Role::where('name', 'super_admin')->firstOrFail();
        $permissionCount = $role->permissions->count();

        $this->actingAs($this->adminWith(['roles.view', 'roles.update']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertActionHidden(TestAction::make('editRole')->arguments(['roleId' => $role->id]));

        $this->forceCall($this->page()->editRoleAction(), [
            'data' => [
                'display_name_ar' => 'مُخترق',
                'display_name_en' => 'Hijacked',
                'permissions' => ['content.view'],
            ],
            'arguments' => ['roleId' => $role->id],
        ]);

        $this->assertDatabaseHas('roles', ['id' => $role->id, 'display_name_en' => 'Super Admin']);
        $this->assertSame($permissionCount, $role->fresh()->permissions->count());
    }

    public function test_a_normal_admin_cannot_touch_a_super_admin_account(): void
    {
        $root = $this->superAdmin();
        $this->actingAs($this->adminWith(['admins.view', 'admins.update']), 'admin');

        Livewire::test(AccessManagementPage::class)
            ->assertTableActionHidden('editAdmin', record: $root)
            ->assertTableActionHidden('toggleStatus', record: $root);

        $this->forceTableCall('toggleStatus', $root);

        $this->assertSame(AccountStatus::Active, $root->fresh()->status);
    }

    public function test_a_normal_admin_cannot_reset_a_super_admin_password(): void
    {
        $root = $this->superAdmin();
        $originalHash = $root->password;

        $this->actingAs($this->adminWith(['admins.view', 'admins.update']), 'admin');

        $this->forceTableCall('editAdmin', $root, [
            'data' => [
                'name' => $root->name,
                'email' => $root->email,
                'password' => 'attacker-password',
                'type' => AdminType::SuperAdmin->value,
                'status' => AccountStatus::Active->value,
                'role' => 'super_admin',
            ],
        ]);

        $this->assertSame($originalHash, $root->fresh()->password);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function page(): AccessManagementPage
    {
        return Livewire::test(AccessManagementPage::class)->instance();
    }

    /**
     * Invokes an action's handler directly, skipping its visible() callback.
     *
     * This is the point of these tests: Filament's callAction()/callTableAction()
     * helpers assert the action is visible before calling it, so they can only
     * ever exercise the UI gate. A hand-crafted Livewire request has no such
     * courtesy, and what has to stop it is the guard clause inside the handler.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function forceCall(Action $action, array $parameters = [], ?Admin $record = null): void
    {
        if ($record !== null) {
            $action->record($record);
        }

        $action->call($parameters);
    }

    /**
     * The same, for an action declared on the page's admins table.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function forceTableCall(string $name, Admin $record, array $parameters = []): void
    {
        $page = $this->page();

        $action = $page->getTable()->getAction($name);

        $this->assertNotNull($action, "The table has no [{$name}] action.");

        $this->forceCall($action, $parameters, $record);
    }

    /**
     * @return array<string, string>
     */
    private function rolesOptions(): array
    {
        $page = $this->page();

        return (new ReflectionMethod($page, 'getRolesOptions'))->invoke($page);
    }
}
