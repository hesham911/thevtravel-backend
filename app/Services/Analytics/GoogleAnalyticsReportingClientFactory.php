<?php

namespace App\Services\Analytics;

use Illuminate\Support\Facades\Cache;
use Spatie\Analytics\AnalyticsClient;
use Spatie\Analytics\AnalyticsClientFactory;

/**
 * Builds a GA4 Data API client from the service-account JSON stored on
 * GoogleAnalyticsSetting — the one seam the dashboard's analytics code has
 * to Google, so tests can swap in a fake client without touching the network.
 *
 * Built directly rather than via the Analytics facade/singleton for the same
 * reason WebsiteAnalyticsReportPage does: the package caches raw API
 * responses through whatever cache Repository it is handed, and this app's
 * CACHE_STORE=database rejects the binary-derived response bytes. An
 * in-memory array store sidesteps that; the callers cache their own
 * plain-scalar results in the default store instead.
 */
class GoogleAnalyticsReportingClientFactory
{
    /**
     * @param  array<string, mixed>  $serviceAccountCredentials  The decoded service-account key file.
     */
    public function make(array $serviceAccountCredentials): AnalyticsClient
    {
        $googleClient = AnalyticsClientFactory::createAuthenticatedGoogleClient([
            'service_account_credentials_json' => $serviceAccountCredentials,
        ]);

        return new AnalyticsClient($googleClient, Cache::store('array'));
    }
}
