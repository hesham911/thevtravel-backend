<?php

namespace App\Services\Landing;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Shared cache for the public, content-driven Landing endpoints (home,
 * about-us, services, contact, privacy-policy, terms-and-conditions,
 * settings) — all unauthenticated, called on essentially every frontend page
 * load, and built from admin-managed content that changes rarely. Every
 * model that feeds one of these endpoints (PageSection, PageSectionItem,
 * ServiceCategory, Service, Project, TeamMember, Testimonial, Setting)
 * flushes the relevant endpoint(s) on every write — the TTL below is a
 * backstop against a cache that outlived its invalidation, not the
 * mechanism keeping it fresh (see App\Services\Marketing\MarketingPixelService
 * for the same pattern elsewhere in the app).
 *
 * Paginated/searchable endpoints (projects, jobs) and live-state endpoints
 * (booking availability) are deliberately not cached here.
 */
class LandingContentCache
{
    private const TTL_SECONDS = 3600;

    /**
     * Resolves resources to a plain array before storing, so a cache hit
     * returns exactly what a miss would have returned — untouched by
     * whichever request happens to trigger the rebuild.
     *
     * @param  Closure(): mixed  $callback
     */
    public function remember(string $endpoint, Closure $callback): mixed
    {
        return Cache::remember(
            $this->key($endpoint, app()->getLocale()),
            self::TTL_SECONDS,
            fn (): mixed => json_decode(json_encode($callback(), JSON_THROW_ON_ERROR), true),
        );
    }

    public function flush(string ...$endpoints): void
    {
        foreach ($endpoints as $endpoint) {
            Cache::forget($this->key($endpoint, 'en'));
            Cache::forget($this->key($endpoint, 'ar'));
        }
    }

    private function key(string $endpoint, string $locale): string
    {
        return "landing.{$endpoint}.{$locale}";
    }
}
