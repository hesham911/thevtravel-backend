<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Geocoding provider
    |--------------------------------------------------------------------------
    |
    | The transfer booking form needs two things a map tile server cannot
    | give it: a place search ("Four Seasons Nile Plaza" → coordinates) and a
    | reverse lookup (a point on the map → a readable address). Both are
    | proxied through this application rather than called from the browser,
    | for three reasons: a provider's usage policy wants one identifiable
    | caller rather than every visitor's browser, the answers are cacheable
    | here and not there, and no key — now or later — is ever shipped to a
    | public page.
    |
    | The default is Nominatim on OpenStreetMap's own public instance, which
    | needs no key and no account. Its usage policy
    | (https://operations.osmfoundation.org/policies/nominatim/) requires an
    | identifying User-Agent with a contact address, at most one request per
    | second, and caching — all three are enforced below and in
    | App\Services\Geocoding\NominatimGeocoder. A deployment with real
    | traffic should point `base_url` at its own Nominatim or Photon
    | instance, or at a hosted plan, rather than leaning on the public one.
    |
    | No paid or key-bearing provider is configured, and none is required.
    |
    */

    'base_url' => env('GEOCODING_BASE_URL', 'https://nominatim.openstreetmap.org'),

    /*
    | The contact the provider's policy asks for. Sent as the User-Agent on
    | every request. Falls back to the application's own name and URL, which
    | is honest but anonymous — set GEOCODING_CONTACT_EMAIL in production so
    | the provider can reach a human before it blocks the host.
    */
    'contact_email' => env('GEOCODING_CONTACT_EMAIL'),

    /*
    | Results are biased towards the country the cars actually drive in, so
    | "Marriott" finds the Cairo one rather than the Warsaw one. An empty
    | value searches the whole world.
    */
    'country_codes' => env('GEOCODING_COUNTRY_CODES', 'eg'),

    /*
    | How long an answer is reused. A place's coordinates and an address at a
    | point do not change on a human timescale, so a day is conservative and
    | keeps the provider's load — and the form's latency — down. Both numbers
    | are in seconds.
    */
    'cache_ttl' => (int) env('GEOCODING_CACHE_TTL', 86400),

    /*
    | The provider's own rate limit, as requests per minute from this
    | application. Nominatim's public instance allows one request per second;
    | 60 per minute is that limit, and the proxy answers 503 rather than
    | queueing when it is reached, so a burst degrades politely instead of
    | getting the host banned.
    */
    'provider_requests_per_minute' => (int) env('GEOCODING_PROVIDER_RPM', 60),

    /* Seconds to wait for the provider before giving up. */
    'timeout' => (int) env('GEOCODING_TIMEOUT', 6),

    /* The most results a search may return. The booking form shows six. */
    'max_results' => (int) env('GEOCODING_MAX_RESULTS', 6),

];
