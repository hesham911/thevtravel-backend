<?php

namespace App\Services\Geocoding;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Place search and reverse lookup against a Nominatim-compatible provider.
 *
 * This is the piece the transfer booking form was missing: the map picker,
 * its search box, its keyboard handling and its loading and error states
 * were all already built, and every one of them sat inert because no
 * geocoding provider existed to answer them. Leaflet and OpenStreetMap
 * tiles draw a map; they do not turn "Four Seasons Nile Plaza" into a point,
 * and they do not turn a point into an address.
 *
 * Why the call is made here and not in the browser:
 *
 *  - OpenStreetMap's Nominatim usage policy wants one identifiable caller
 *    with a contact address, not every visitor's browser. That identity is
 *    an application-level fact and belongs in an application-level request.
 *  - Answers are cached here, where one guest's lookup serves the next.
 *    A browser cache serves nobody but that browser.
 *  - The provider's own rate limit is honoured once, globally, rather than
 *    hoped for per visitor.
 *  - A provider that later needs a key never gets one shipped to a public
 *    page.
 *
 * Nothing here is paid and nothing here needs an account: the default
 * provider is OpenStreetMap's public instance. See config/geocoding.php for
 * the configuration, including the contact address its policy asks for.
 */
class NominatimGeocoder
{
    /** The provider's budget, kept under one key so every caller shares it. */
    private const RATE_LIMIT_KEY = 'geocoding:provider';

    /**
     * Places matching a free-text query, best first.
     *
     * @return list<GeocodingResult>
     *
     * @throws GeocodingUnavailableException
     */
    public function search(string $query, string $language): array
    {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $rows = $this->request('search', [
            'q' => $query,
            'format' => 'jsonv2',
            'addressdetails' => 0,
            'limit' => $this->maxResults(),
            ...$this->countryFilter(),
        ], $language);

        if (! is_array($rows)) {
            return [];
        }

        $results = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $result = GeocodingResult::fromProviderRow(
                $row['display_name'] ?? null,
                $row['lat'] ?? null,
                $row['lon'] ?? null,
            );

            if ($result !== null) {
                $results[] = $result;
            }
        }

        return array_slice($results, 0, $this->maxResults());
    }

    /**
     * The readable address at a point, or null when the provider knows of
     * none there — the middle of the Western Desert has coordinates and no
     * address, and saying so is a real answer.
     *
     * @throws GeocodingUnavailableException
     */
    public function reverse(float $latitude, float $longitude, string $language): ?GeocodingResult
    {
        $row = $this->request('reverse', [
            // Six decimals is roughly a tenth of a metre: finer than any
            // guest can tap, and it keeps the cache key — and therefore the
            // cache hit rate — from being defeated by float noise.
            'lat' => number_format($latitude, 6, '.', ''),
            'lon' => number_format($longitude, 6, '.', ''),
            'format' => 'jsonv2',
            'addressdetails' => 0,
            'zoom' => 18,
        ], $language);

        if (! is_array($row)) {
            return null;
        }

        return GeocodingResult::fromProviderRow(
            $row['display_name'] ?? null,
            $row['lat'] ?? $latitude,
            $row['lon'] ?? $longitude,
        );
    }

    /** Whether a provider is configured at all. */
    public function isConfigured(): bool
    {
        return filled(config('geocoding.base_url'));
    }

    /**
     * One provider call, cached and rate limited.
     *
     * The cache is checked before the rate limiter on purpose: a cached
     * answer costs the provider nothing, so it must never be refused for
     * exceeding the provider's budget.
     *
     * @param  array<string, mixed>  $parameters
     *
     * @throws GeocodingUnavailableException
     */
    private function request(string $path, array $parameters, string $language): mixed
    {
        if (! $this->isConfigured()) {
            throw new GeocodingUnavailableException('No geocoding provider is configured.');
        }

        $cacheKey = 'geocoding:'.$path.':'.$language.':'.md5(json_encode($parameters, JSON_THROW_ON_ERROR));
        $ttl = (int) config('geocoding.cache_ttl', 86400);

        $cached = Cache::get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        if (! RateLimiter::attempt(
            self::RATE_LIMIT_KEY,
            (int) config('geocoding.provider_requests_per_minute', 60),
            fn () => true,
        )) {
            throw new GeocodingUnavailableException('The geocoding provider\'s request budget for this minute is used up.');
        }

        $url = rtrim((string) config('geocoding.base_url'), '/').'/'.$path;

        try {
            $response = Http::withHeaders([
                // The provider's policy requires an identifying agent with a
                // way to reach a human. Anonymous traffic is what gets a host
                // blocked.
                'User-Agent' => $this->userAgent(),
                'Accept' => 'application/json',
                'Accept-Language' => $language,
            ])
                ->timeout((int) config('geocoding.timeout', 6))
                ->get($url, $parameters);
        } catch (ConnectionException $exception) {
            // Never silent: a booking form that cannot find an address is a
            // booking that does not happen, so the reason is always logged.
            Log::warning('Geocoding provider unreachable.', ['path' => $path, 'reason' => $exception->getMessage()]);

            throw new GeocodingUnavailableException('The geocoding provider could not be reached.', previous: $exception);
        }

        if ($response->failed()) {
            Log::warning('Geocoding provider returned an error.', ['path' => $path, 'status' => $response->status()]);

            throw new GeocodingUnavailableException("The geocoding provider answered {$response->status()}.");
        }

        $payload = $response->json();

        Cache::put($cacheKey, $payload, $ttl);

        return $payload;
    }

    /**
     * The country bias, as the provider's own parameter — omitted entirely
     * when none is configured, so a worldwide search stays possible.
     *
     * @return array<string, string>
     */
    private function countryFilter(): array
    {
        $countries = trim((string) config('geocoding.country_codes', ''));

        return $countries === '' ? [] : ['countrycodes' => $countries];
    }

    private function maxResults(): int
    {
        return max(1, (int) config('geocoding.max_results', 6));
    }

    private function userAgent(): string
    {
        $name = (string) config('app.name', 'Laravel');
        $contact = config('geocoding.contact_email') ?: config('app.url');

        return "{$name} transfer-booking geocoding ({$contact})";
    }
}
