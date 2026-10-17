<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetAdminLocale
{
    private const SUPPORTED_LOCALES = ['ar', 'en'];

    private const DEFAULT_LOCALE = 'ar';

    public function handle(Request $request, Closure $next): Response
    {
        App::setLocale($this->resolveLocale($request));

        return $next($request);
    }

    /**
     * Resolve the panel locale, most specific source first.
     *
     * The session is what the switcher writes on every click, so it is the
     * freshest signal and wins outright — including over a stored preference
     * that disagrees with it, which is simply an admin who has switched
     * language for the current session.
     *
     * Only when the session says nothing at all — a fresh login, a new device,
     * an expired session — does the stored column speak. That is the whole
     * point of persisting it: the preference has to outlive the session that
     * set it.
     *
     * Reading is deliberately read-only. Copying the stored value back into the
     * session here would make the first request of a session overwrite whatever
     * the admin picks next, and writing it to the column would let a mere page
     * load rewrite a preference nobody touched.
     */
    private function resolveLocale(Request $request): string
    {
        $sessionLocale = $request->hasSession() ? $request->session()->get('admin_locale') : null;

        if ($this->isSupported($sessionLocale)) {
            return $sessionLocale;
        }

        /** @var Admin|null $admin */
        $admin = $request->user('admin');

        // A stored locale that is no longer supported (a locale retired since
        // it was saved) must not be trusted into App::setLocale().
        if ($admin !== null && $this->isSupported($admin->locale)) {
            return $admin->locale;
        }

        return self::DEFAULT_LOCALE;
    }

    private function isSupported(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::SUPPORTED_LOCALES, strict: true);
    }
}
