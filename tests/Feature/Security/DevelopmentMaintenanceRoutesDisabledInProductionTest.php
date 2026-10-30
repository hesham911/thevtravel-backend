<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Application;
use Tests\TestCase;

/**
 * The development diagnostics must not exist in production at all.
 *
 * routes/web.php registers them only in local and testing, so the guarantee
 * being pinned here is about route registration rather than authorization:
 * nothing is in the route table to cache, to authorize, or to answer. That is
 * what keeps `route:cache` on the production host from ever capturing an .env
 * editor.
 *
 * This class boots its own application with APP_ENV=production, which is why
 * it does not use RefreshDatabase: `migrate:fresh` refuses to run unconfirmed
 * in production, and none of these assertions need the database.
 */
class DevelopmentMaintenanceRoutesDisabledInProductionTest extends TestCase
{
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

    /**
     * The URIs the production route table must not contain, as the router
     * stores them — no leading slash.
     *
     * @var list<string>
     */
    private const FORBIDDEN_URIS = [
        'debug-center',
        'debug-center/migrate',
        'debug-center/seed',
        'debug-center/clear-logs',
        'debug-logs',
        'debug-logs/clear',
        'env-manager',
        'env-manager/update',
    ];

    /**
     * APP_ENV as the surrounding test run left it, so this class does not leak
     * a production environment into the tests that follow it.
     *
     * @var array<string, string|false|null>
     */
    private array $previousAppEnv = [];

    public function createApplication(): Application
    {
        $this->previousAppEnv = [
            'env' => $_ENV['APP_ENV'] ?? null,
            'server' => $_SERVER['APP_ENV'] ?? null,
            'putenv' => getenv('APP_ENV'),
        ];

        $_ENV['APP_ENV'] = 'production';
        $_SERVER['APP_ENV'] = 'production';
        putenv('APP_ENV=production');

        try {
            return parent::createApplication();
        } finally {
            $this->restoreAppEnv();
        }
    }

    public function test_the_application_really_booted_in_production(): void
    {
        // Without this the whole class could pass while asserting nothing.
        $this->assertSame('production', $this->app->environment());
        $this->assertTrue($this->app->isProduction());
    }

    public function test_no_development_maintenance_route_is_registered(): void
    {
        $registered = collect($this->app['router']->getRoutes()->getRoutes())
            ->map(fn ($route): string => $route->uri())
            ->all();

        foreach (self::FORBIDDEN_URIS as $uri) {
            $this->assertNotContains($uri, $registered, "$uri is in the production route table");
        }

        foreach (['debug.index', 'debug.migrate', 'debug.seed', 'debug.clear-logs'] as $name) {
            $this->assertFalse($this->app['router']->has($name), "Route name $name exists in production");
        }
    }

    public function test_every_development_maintenance_endpoint_answers_404(): void
    {
        foreach (self::ENDPOINTS as [$method, $path]) {
            $this->{$method}($path)->assertNotFound("$method $path answered in production");
        }
    }

    public function test_env_contents_are_never_returned_in_production(): void
    {
        foreach (['/env-manager', '/debug-logs'] as $path) {
            $response = $this->get($path);

            $response->assertNotFound();

            $body = (string) $response->getContent();

            foreach (['APP_KEY', 'DB_PASSWORD', 'DB_USERNAME', 'MAIL_PASSWORD'] as $secret) {
                $this->assertStringNotContainsString($secret, $body, "$path leaked $secret");
            }
        }
    }

    public function test_the_public_api_and_the_admin_panel_are_still_registered(): void
    {
        $router = $this->app['router'];

        $this->assertTrue($router->has('filament.admin.auth.login'), 'Filament login route missing in production.');
        $this->assertTrue($router->has('seo.sitemap'), 'Sitemap route missing in production.');
        $this->assertTrue($router->has('seo.robots'), 'Robots route missing in production.');

        $publicApiRoutes = collect($router->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/public/'))
            ->count();

        $this->assertGreaterThan(0, $publicApiRoutes, 'The public API is not registered in production.');
    }

    private function restoreAppEnv(): void
    {
        if ($this->previousAppEnv === []) {
            return;
        }

        if ($this->previousAppEnv['env'] === null) {
            unset($_ENV['APP_ENV']);
        } else {
            $_ENV['APP_ENV'] = $this->previousAppEnv['env'];
        }

        if ($this->previousAppEnv['server'] === null) {
            unset($_SERVER['APP_ENV']);
        } else {
            $_SERVER['APP_ENV'] = $this->previousAppEnv['server'];
        }

        $this->previousAppEnv['putenv'] === false
            ? putenv('APP_ENV')
            : putenv('APP_ENV='.$this->previousAppEnv['putenv']);

        $this->previousAppEnv = [];
    }
}
