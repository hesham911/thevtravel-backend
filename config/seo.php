<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public Site Base URL
    |--------------------------------------------------------------------------
    |
    | The base URL of the site search engines actually index. The frontend is
    | a separate application, so sitemap <loc> entries, hreflang alternates
    | and generated canonical URLs are built against this rather than the
    | API's own APP_URL.
    |
    | Falls back through the FRONTEND_URL this project already uses for
    | password-reset/verification links (see config/auth_features.php), and
    | finally to APP_URL, so the feature is safe without any new .env entry.
    |
    */
    'public_base_url' => rtrim(
        env('SEO_PUBLIC_BASE_URL', env('FRONTEND_URL', env('APP_URL', 'http://localhost'))),
        '/'
    ),

    // Locale prefixes with one shared path or journey slug across languages.
    'localized_urls' => true,

    // Public CMS routes implemented by the Nuxt application. Arbitrary admin
    // paths cannot advertise nonexistent pages or private application URLs.
    'public_page_paths' => ['/', '/about', '/contact', '/faq', '/how-booking-works', '/privacy-policy', '/terms-and-conditions', '/journeys', '/transfers'],

    /*
    |--------------------------------------------------------------------------
    | Sitemap Cache TTL (seconds)
    |--------------------------------------------------------------------------
    |
    | How long the generated /sitemap.xml is cached. The SEO admin screens
    | forget the cache when they save, so this only bounds staleness caused
    | by page edits made elsewhere.
    |
    */
    'sitemap_cache_ttl' => (int) env('SEO_SITEMAP_CACHE_TTL', 3600),

];
