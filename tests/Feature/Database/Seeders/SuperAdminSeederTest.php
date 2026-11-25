<?php

namespace Tests\Feature\Database\Seeders;

use App\Enums\AdminType;
use App\Models\Admin;
use Database\Seeders\RolesPermissionsSeeder;
use Database\Seeders\SuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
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
        Config::set('auth_features.super_admin.password', 'Configured123!Safe');

        $this->seed(SuperAdminSeeder::class);

        $this->assertDatabaseHas('admins', [
            'email' => 'configured-admin@example.com',
        ]);
    }

    public function test_seeder_skips_admin_initialization_without_explicit_credentials(): void
    {
        Config::set('auth_features.super_admin.email', null);
        Config::set('auth_features.super_admin.password', null);

        $this->seed(SuperAdminSeeder::class);

        $this->assertDatabaseCount('admins', 0);
    }

    public function test_seeder_accepts_explicit_password_without_custom_complexity_requirements(): void
    {
        Config::set('auth_features.super_admin.email', 'configured-admin@example.com');
        Config::set('auth_features.super_admin.password', 'password');

        $this->seed(SuperAdminSeeder::class);

        $admin = Admin::where('email', 'configured-admin@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('password', $admin->password));
        $this->assertTrue($admin->hasRole('super_admin'));
    }

    /** @return array<string, array{mixed, mixed, string}> */
    public static function invalidCredentials(): array
    {
        return [
            'missing email' => [null, 'password', 'Set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD'],
            'missing password' => ['configured-admin@example.com', '', 'Set SUPER_ADMIN_EMAIL and SUPER_ADMIN_PASSWORD'],
            'invalid email' => ['invalid-email', 'password', 'invalid SUPER_ADMIN_EMAIL'],
            'unhashable password' => ['configured-admin@example.com', "invalid\0password", 'cannot be hashed'],
        ];
    }

    #[DataProvider('invalidCredentials')]
    public function test_invalid_credentials_warn_and_skip_without_throwing(mixed $email, mixed $password, string $warning): void
    {
        Config::set('auth_features.super_admin.email', $email);
        Config::set('auth_features.super_admin.password', $password);

        $this->artisan('db:seed', ['--class' => SuperAdminSeeder::class, '--force' => true])
            ->expectsOutputToContain($warning)
            ->assertSuccessful();

        $this->assertDatabaseCount('admins', 0);
    }

    public function test_reseed_preserves_an_existing_admin_password_status_and_type(): void
    {
        $admin = Admin::factory()->suspended()->create();
        $original = $admin->fresh()->getRawOriginal();
        Config::set('auth_features.super_admin.email', $admin->email);
        Config::set('auth_features.super_admin.password', 'Replacement123!Safe');

        $this->seed(SuperAdminSeeder::class);

        $this->assertSame($original, $admin->fresh()->getRawOriginal());
        $this->assertFalse($admin->fresh()->hasRole('super_admin'));
    }

    public function test_reseed_does_not_restore_or_promote_a_deleted_admin(): void
    {
        $admin = Admin::factory()->create();
        $admin->delete();
        $original = $admin->fresh()->getRawOriginal();
        Config::set('auth_features.super_admin.email', $admin->email);
        Config::set('auth_features.super_admin.password', 'password');

        $this->seed(SuperAdminSeeder::class);

        $this->assertSame($original, $admin->fresh()->getRawOriginal());
        $this->assertFalse($admin->fresh()->hasRole('super_admin'));
    }

    public function test_seeder_creates_admin_with_super_admin_type(): void
    {
        Config::set('auth_features.super_admin.email', 'configured-admin@example.com');
        Config::set('auth_features.super_admin.password', 'Configured123!Safe');

        $this->seed(SuperAdminSeeder::class);

        $admin = Admin::query()->where('email', config('auth_features.super_admin.email'))->firstOrFail();

        $this->assertSame(AdminType::SuperAdmin, $admin->type);
        $this->assertTrue(Hash::check('Configured123!Safe', $admin->password));
        $this->assertTrue($admin->hasRole('super_admin'));
    }

    public function test_no_email_logic_references_legacy_root_email(): void
    {
        $contents = file_get_contents(base_path('database/seeders/SuperAdminSeeder.php'));

        $this->assertStringNotContainsString('legacy-root@example.test', $contents);
    }
}
