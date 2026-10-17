<?php

namespace App\Support\Media;

/**
 * Absolutizes a storage URL that is about to leave the application through a
 * public API response.
 *
 * Admin-managed media lives on the `filament_public` disk, whose url is
 * host-relative (`/storage/...`) so the Filament panel — served from its own
 * subdomain — loads previews same-origin instead of having them blocked by
 * CORS. That relative form is correct for the panel and wrong for the API: the
 * public API's consumer is a separately hosted frontend, which has no origin to
 * resolve a relative path against, so every media URL it receives has to be
 * absolute.
 *
 * The two disks share one directory, so this only ever supplies a missing
 * authority. A URL that already carries a scheme — media still stored on the
 * `public` disk, or on a remote disk such as S3 — is returned untouched, which
 * is what keeps media written before this change working exactly as it did.
 *
 * APP_URL is used rather than the `url()` helper on purpose: `url()` resolves
 * against the CURRENT request's host, so an API response rendered while the
 * admin panel is the active host would silently be given the admin origin.
 * The public base is a property of the application, not of the request.
 */
final class PublicMediaUrl
{
    public static function make(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        // parse_url() reports a scheme only for a genuinely absolute URL, and
        // treats protocol-relative `//host/path` as having a host — both are
        // already resolvable by the frontend and are left alone.
        $parts = parse_url($url);

        if (isset($parts['scheme']) || isset($parts['host'])) {
            return $url;
        }

        return rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
    }
}
