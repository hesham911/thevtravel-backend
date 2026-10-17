<?php

namespace Tests\Feature\Database\Seeders;

use App\Enums\AdminType;
use App\Models\Admin;
use Database\Seeders\RolesPermissionsSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class SuperAdminSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
    }

    public function test_seeder_uses_email_from_config(): void
    {
        Config::set('auth_features.super_admin.email', 'configured-admin@example.com');
        Config::set('auth_features.super_admin.password', 'Password123!');

        $this->seed(SuperAdminSeeder::class);

        $this->assertDatabaseHas('admins', [
            'email' => 'configured-admin@example.com',
        ]);
    }

    /**
     * The fallback lives in config/auth_features.php as env()'s second
     * argument, so it only applies when SUPER_ADMIN_EMAIL is absent. This
     * environment does define it, so the config file is re-evaluated with the
     * variable unset to exercise the real fallback instead of asserting a
     * hard-coded address that any rebrand would invalidate.
     */
    public function test_seeder_falls_back_to_default_email_when_not_configured(): void
    {
        $default = $this->configuredDefaultWithoutEnvOverride();

        $this->assertNotEmpty($default, 'config/auth_features.php declares no fallback super admin email.');
        $this->assertStringContainsString('@', $default);

        Config::set('auth_features.super_admin.email', $default);

        $this->seed(SuperAdminSeeder::class);

        $this->assertDatabaseHas('admins', [
            'email' => $default,
        ]);
    }

    /**
     * Re-reads config/auth_features.php with SUPER_ADMIN_EMAIL removed from
     * every env source, then restores the original value.
     */
    private function configuredDefaultWithoutEnvOverride(): string
    {
        $original = $_ENV['SUPER_ADMIN_EMAIL'] ?? $_SERVER['SUPER_ADMIN_EMAIL'] ?? getenv('SUPER_ADMIN_EMAIL');

        unset($_ENV['SUPER_ADMIN_EMAIL'], $_SERVER['SUPER_ADMIN_EMAIL']);
        putenv('SUPER_ADMIN_EMAIL');

        try {
            $fresh = require config_path('auth_features.php');

            return (string) $fresh['super_admin']['email'];
        } finally {
            if ($original !== false && $original !== null) {
                $_ENV['SUPER_ADMIN_EMAIL'] = $original;
                $_SERVER['SUPER_ADMIN_EMAIL'] = $original;
                putenv('SUPER_ADMIN_EMAIL='.$original);
            }
        }
    }

    public function test_seeder_creates_admin_with_super_admin_type(): void
    {
        $this->seed(SuperAdminSeeder::class);

        $admin = Admin::query()->where('email', config('auth_features.super_admin.email'))->firstOrFail();

        $this->assertSame(AdminType::SuperAdmin, $admin->type);
        $this->assertTrue($admin->hasRole('super_admin'));
    }

    public function test_no_email_logic_references_legacy_root_email(): void
    {
        $contents = file_get_contents(base_path('database/seeders/SuperAdminSeeder.php'));

        $this->assertStringNotContainsString('legacy-root@example.test', $contents);
    }
}
