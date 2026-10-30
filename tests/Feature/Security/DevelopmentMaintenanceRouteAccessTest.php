<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Who may reach the development diagnostics inside a development environment.
 *
 * These endpoints read and rewrite .env, run migrations and seeders, and dump
 * the application log, so inside local and testing they are held to the real
 * Super Admin and everyone else is answered 404 — the same status production
 * gives, so the paths never confirm they exist.
 *
 * The destructive endpoints are only ever asserted on the refusal path. A test
 * that drove POST /debug-center/migrate or POST /env-manager/update through to
 * success would run migrations and rewrite the developer's own .env, so the
 * "still works" side is covered by the two endpoints that only read.
 */
class DevelopmentMaintenanceRouteAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every development-only endpoint, as method and path.
     *
     * @var list<array{0: string, 1: string}>
     */
    private const ENDPOINTS = [
        ['get', '/debug-center'],
        ['post', '/debug-center/migrate'],
        ['post', '/debug-center/seed'],
        ['post', '/debug-center/clear-logs'],
        ['get', '/debug-logs'],
        ['get', '/debug-logs/clear'],
        ['get', '/env-manager'],
        ['post', '/env-manager/update'],
    ];

    private ?string $createdLogFile = null;

    protected function tearDown(): void
    {
        if ($this->createdLogFile !== null) {
            File::delete($this->createdLogFile);
            $this->createdLogFile = null;
        }

        parent::tearDown();
    }

    public function test_the_suite_runs_in_a_development_environment(): void
    {
        $this->assertTrue(
            $this->app->environment(['local', 'testing']),
            'The development-side assertions below are only meaningful while the routes are registered.',
        );
    }

    public function test_a_guest_is_refused_every_development_maintenance_endpoint(): void
    {
        foreach (self::ENDPOINTS as [$method, $path]) {
            $this->{$method}($path)->assertNotFound("$method $path answered a guest");
        }
    }

    public function test_an_ordinary_admin_is_refused_every_development_maintenance_endpoint(): void
    {
        $this->actingAs(Admin::factory()->create(), 'admin');

        foreach (self::ENDPOINTS as [$method, $path]) {
            $this->{$method}($path)->assertNotFound("$method $path answered an ordinary admin");
        }
    }

    public function test_a_suspended_super_admin_is_refused_every_development_maintenance_endpoint(): void
    {
        $this->actingAs(Admin::factory()->superAdmin()->suspended()->create(), 'admin');

        foreach (self::ENDPOINTS as [$method, $path]) {
            $this->{$method}($path)->assertNotFound("$method $path answered a suspended super admin");
        }
    }

    public function test_a_guest_is_never_shown_env_contents(): void
    {
        $response = $this->get('/env-manager');

        $response->assertNotFound();

        $body = $response->getContent();

        foreach (['APP_KEY', 'DB_PASSWORD', 'DB_USERNAME', 'MAIL_PASSWORD'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $body);
        }
    }

    public function test_a_super_admin_can_still_open_the_debug_dashboard(): void
    {
        $this->actingAs(Admin::factory()->superAdmin()->create(), 'admin');

        $this->get('/debug-center')->assertOk();
    }

    public function test_a_super_admin_can_still_open_the_log_viewer(): void
    {
        $this->ensureLogFileExists();
        $this->actingAs(Admin::factory()->superAdmin()->create(), 'admin');

        $response = $this->get('/debug-logs');

        // Asserted on the status alone: the body is the application log.
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_a_super_admin_can_still_open_the_env_manager(): void
    {
        $this->actingAs(Admin::factory()->superAdmin()->create(), 'admin');

        $response = $this->get('/env-manager');

        // Asserted on the status alone: a content assertion that failed would
        // print the real .env into the test output.
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_the_guard_leaves_the_public_api_and_the_admin_panel_alone(): void
    {
        $this->getJson('/api/public/faqs')->assertOk();
        $this->get('/sitemap.xml')->assertOk();

        $this->assertTrue(
            $this->app['router']->has('filament.admin.auth.login'),
            'The Filament login route should still be registered.',
        );
    }

    /**
     * The log viewer answers 404 of its own accord when there is no log file,
     * which is the status the guard also uses. Guaranteeing the file exists is
     * what makes a 200 mean "the guard let this through".
     */
    private function ensureLogFileExists(): void
    {
        $path = storage_path('logs/laravel.log');

        if (File::exists($path)) {
            return;
        }

        File::ensureDirectoryExists(dirname($path));
        File::put($path, '');

        $this->createdLogFile = $path;
    }
}
