<?php

namespace App\Http\Middleware;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the development-only diagnostics: the debug dashboard, the log
 * viewer and the .env editor.
 */
class EnsureDevelopmentMaintenanceAccess
{
    /**
     * The environments these endpoints may answer in at all.
     *
     * The same pair PurgeJourneyDemoDataCommand refuses to run outside.
     * `testing` is listed so this guard's own behaviour can be asserted, and
     * neither name is ever a deployed environment.
     */
    private const ALLOWED_ENVIRONMENTS = ['local', 'testing'];

    /**
     * Everything is refused with 404 rather than 401 or 403.
     *
     * These paths leak by existing: a 403 on /env-manager tells an
     * unauthenticated visitor that an .env editor is there and worth
     * attacking. 404 is what the router itself answers in production, where
     * the routes are never registered, so the endpoints look the same from
     * outside whether or not they exist.
     *
     * The environment check is repeated here on purpose, even though
     * routes/web.php already skips registration in production. A route cache
     * built on a developer's machine and shipped to the server carries the
     * registration with it; this is the layer that stops that mistake from
     * exposing .env.
     *
     * Access is held to the real Super Admin — the project's rule for the
     * protected root account, as in AccessManagementPage — because these
     * endpoints rewrite .env and run migrations and seeders, not because they
     * read anything a lesser admin may not see. The status check matches
     * Admin::canAccessPanel(): an account that can no longer open the panel
     * must not keep a way to rewrite .env.
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(app()->environment(self::ALLOWED_ENVIRONMENTS), 404);

        $admin = $request->user('admin');

        abort_unless(
            $admin instanceof Admin
                && $admin->type === AdminType::SuperAdmin
                && $admin->status === AccountStatus::Active,
            404,
        );

        return $next($request);
    }
}
