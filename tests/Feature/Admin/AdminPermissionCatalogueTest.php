<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Support\Authorization\AdminPermissions;
use App\Support\Authorization\AdminPermissionSync;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The permission catalogue, and how an existing database gets the rest of it.
 *
 * The defect these cover was silent and cost a release. Two finance
 * permissions — recording what a departure cost, and recording that the
 * driver was paid — were declared in the policies and written only by the
 * roles seeder. A seeder is not an upgrade path: `composer setup` and every
 * deployment run `migrate` and never `db:seed`, so the two rows reached a
 * fresh install and no existing one. Admin::holdsPermission() answers false
 * for a name that does not exist, so both actions rendered for nobody at
 * all, super admin included, and nothing anywhere said why.
 *
 * Two things are therefore asserted here, and they are different things:
 * that nothing in the application asks for a permission the catalogue does
 * not name, and that a database missing part of the catalogue is brought up
 * to it without disturbing what an operator has decided.
 */
class AdminPermissionCatalogueTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The two the release shipped without. Named rather than derived: these
     * are the ones that were actually missing, and a test that recomputed
     * them from the catalogue would assert nothing.
     *
     * @var list<string>
     */
    private const SHIPPED_MISSING = [
        'journey_departures.record_expenses',
        'journey_bookings.pay_driver',
    ];

    /**
     * Every permission the application asks for exists in the catalogue.
     *
     * This is the check that would have caught the defect on the commit that
     * introduced it. The policies and resources name permissions as string
     * literals, and a literal that no catalogue entry matches is not a
     * compile error, not a runtime error and not a 403 anybody can explain —
     * it is an action that silently exists for nobody.
     */
    public function test_every_permission_the_application_asks_for_is_in_the_catalogue(): void
    {
        $catalogue = AdminPermissions::names();
        $asked = [];

        foreach ($this->sourceFiles() as $file) {
            $source = (string) file_get_contents($file);

            // holdsPermission('x'), can('x'), checkPermissionTo('x') and the
            // permission strings policies hand to them.
            preg_match_all(
                "/(?:holdsPermission|hasPermissionTo|checkPermissionTo|givePermissionTo|permission)\(\s*'([a-z_]+\.[a-z_]+)'/",
                $source,
                $matches,
            );

            foreach ($matches[1] as $name) {
                $asked[$name] = $file;
            }
        }

        $this->assertNotEmpty($asked, 'The scan found no permission checks at all, so it is asserting nothing.');

        $unknown = array_diff_key($asked, array_flip($catalogue));

        $this->assertSame([], $unknown, 'These permissions are checked in code and absent from AdminPermissions: '
            .implode(', ', array_map(
                fn (string $name, string $file): string => $name.' ('.basename($file).')',
                array_keys($unknown),
                array_values($unknown),
            )));
    }

    /** A freshly seeded database holds the whole catalogue. */
    public function test_a_fresh_installation_holds_the_whole_catalogue(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $this->assertSame([], app(AdminPermissionSync::class)->missing());

        $superAdmin = Role::where('name', AdminPermissions::SUPER_ADMIN)
            ->where('guard_name', AdminPermissions::GUARD)
            ->firstOrFail();

        $this->assertSame(
            [],
            array_diff(AdminPermissions::names(), $superAdmin->permissions->pluck('name')->all()),
            'The super admin role is defined as holding everything.',
        );
    }

    /**
     * The upgrade an existing installation gets, and what it must not touch.
     *
     * The database is put back into the exact state the release left it in —
     * the catalogue minus two permissions, with every role as it was — and
     * then migrated forward.
     */
    public function test_an_existing_database_receives_the_missing_permissions_without_disturbing_other_roles(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $staff = Role::where('name', 'content_manager')
            ->where('guard_name', AdminPermissions::GUARD)
            ->firstOrFail();

        // An operator's own decision, made on the Permissions page: one
        // permission granted beyond the baseline and one taken away. Neither
        // may be rewritten by an upgrade.
        $staff->givePermissionTo('journey_reviews.view');
        $staff->revokePermissionTo('content.delete');
        $staffBefore = $staff->fresh()->permissions->pluck('name')->sort()->values()->all();

        // Back to the state the release shipped: the two rows gone, and with
        // them every role's grant of them.
        Permission::where('guard_name', AdminPermissions::GUARD)
            ->whereIn('name', self::SHIPPED_MISSING)
            ->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $sync = app(AdminPermissionSync::class);
        $this->assertEqualsCanonicalizing(self::SHIPPED_MISSING, $sync->missing());

        $result = $sync->run();

        $this->assertEqualsCanonicalizing(self::SHIPPED_MISSING, $result['created']);
        $this->assertEqualsCanonicalizing(self::SHIPPED_MISSING, $result['granted_to_super_admin']);
        $this->assertSame([], $sync->missing());

        $this->assertSame(
            $staffBefore,
            $staff->fresh()->permissions->pluck('name')->sort()->values()->all(),
            'An upgrade changes no role but super_admin: a grant an operator made stays made, and one they withdrew is not handed back.',
        );

        foreach (['admin', 'content_manager'] as $name) {
            $held = Role::where('name', $name)->where('guard_name', AdminPermissions::GUARD)
                ->firstOrFail()->permissions->pluck('name')->all();

            $this->assertSame(
                [],
                array_intersect($held, self::SHIPPED_MISSING),
                "The upgrade must not grant a finance permission to the $name role.",
            );
        }
    }

    /** Running the sync again changes nothing. */
    public function test_the_sync_is_idempotent(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $before = Permission::where('guard_name', AdminPermissions::GUARD)->count();
        $result = app(AdminPermissionSync::class)->run();

        $this->assertSame(['created' => [], 'granted_to_super_admin' => []], $result);
        $this->assertSame($before, Permission::where('guard_name', AdminPermissions::GUARD)->count());
    }

    /** The command reports a gap without writing, and then closes it. */
    public function test_the_command_reports_a_gap_before_it_closes_it(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        Permission::where('guard_name', AdminPermissions::GUARD)
            ->whereIn('name', self::SHIPPED_MISSING)
            ->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Artisan::call('permissions:sync', ['--dry-run' => true]);
        $dryRun = Artisan::output();

        foreach (self::SHIPPED_MISSING as $name) {
            $this->assertStringContainsString($name, $dryRun);
        }

        $this->assertEqualsCanonicalizing(
            self::SHIPPED_MISSING,
            app(AdminPermissionSync::class)->missing(),
            'A dry run writes nothing.',
        );

        Artisan::call('permissions:sync');

        $this->assertSame([], app(AdminPermissionSync::class)->missing());
    }

    /**
     * A permission the database does not hold denies access instead of
     * throwing — but no longer in silence.
     *
     * Failing closed is right: a permission that does not exist cannot have
     * been granted to anybody, and answering "no" can only ever deny. What
     * was wrong was that nothing said so. There is deliberately no super
     * admin bypass here; the gap is reported and fixed, not concealed.
     */
    public function test_an_unknown_permission_is_denied_rather_than_raised(): void
    {
        $this->seed(RolesPermissionsSeeder::class);

        $admin = Admin::factory()->create();
        $admin->assignRole(AdminPermissions::SUPER_ADMIN);

        $this->assertFalse($admin->holdsPermission('nothing.declares_this'));
        $this->assertTrue($admin->holdsPermission('journey_departures.record_expenses'));
    }

    /** @return list<string> */
    private function sourceFiles(): array
    {
        $files = [];

        foreach (['Policies', 'Filament', 'Models', 'Actions', 'Services', 'Http'] as $directory) {
            $path = app_path($directory);

            if (! is_dir($path)) {
                continue;
            }

            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path)) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }
}
