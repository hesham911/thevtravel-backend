<?php

use App\Http\Controllers\DebugController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SystemLogController;
use App\Http\Middleware\EnsureDevelopmentMaintenanceAccess;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// Crawler-facing files. Generated from page SEO settings rather than shipped
// as static files under public/ — a static file of the same name would be
// served by the webserver before routing ever runs and silently shadow these.
Route::get('/sitemap.xml', [SitemapController::class, 'sitemap'])->name('seo.sitemap');
Route::get('/robots.txt', [SitemapController::class, 'robots'])->name('seo.robots');

// Extensionless upstream aliases avoid webserver rules that reserve robots.txt
// for static files. Nuxt forwards its public crawler URLs to these handlers.
Route::get('/seo/sitemap', [SitemapController::class, 'sitemap'])->name('seo.upstream.sitemap');
Route::get('/seo/robots', [SitemapController::class, 'robots'])->name('seo.upstream.robots');

// Development-only diagnostics and maintenance: the debug dashboard, the log
// viewer and the .env editor. They read and rewrite .env, run migrations and
// seeders, and dump the application log, so they are not registered outside
// local and testing at all — in production these paths simply do not exist,
// and `route:cache` run on the production host cannot capture them.
//
// Registration is the first layer, not the only one: a route cache built in
// local and shipped to the server would carry these routes with it, so
// EnsureDevelopmentMaintenanceAccess re-checks the environment per request and
// holds access to the real Super Admin.
if (app()->environment(['local', 'testing'])) {
    Route::middleware(EnsureDevelopmentMaintenanceAccess::class)->group(function (): void {
        Route::prefix('debug-center')->group(function (): void {
            Route::get('/', [DebugController::class, 'index'])->name('debug.index');
            Route::post('/migrate', [DebugController::class, 'migrate'])->name('debug.migrate');
            Route::post('/seed', [DebugController::class, 'seed'])->name('debug.seed');
            Route::post('/clear-logs', [DebugController::class, 'clearLogs'])->name('debug.clear-logs');
        });

        Route::get('/debug-logs', [SystemLogController::class, 'index']);
        Route::get('/debug-logs/clear', [SystemLogController::class, 'clear']);

        Route::get('/env-manager', [SystemLogController::class, 'showEnv']);
        Route::post('/env-manager/update', [SystemLogController::class, 'updateEnv']);
    });
}
