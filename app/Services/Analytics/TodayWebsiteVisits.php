<?php

namespace App\Services\Analytics;

use App\Models\GoogleAnalyticsSetting;
use Google\Analytics\Data\V1beta\DateRange;
use Google\Analytics\Data\V1beta\Metric;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Today's website visits for the admin dashboard, read from GA4.
 *
 * "Visits" is GA4's `sessions` metric. The report asks Google for the
 * relative range `today`..`today`, which GA4 resolves in the PROPERTY's
 * reporting timezone — the same "today" an admin sees inside Google
 * Analytics itself, and not necessarily the app's (UTC) calendar day that
 * the booking/application stats use.
 *
 * The answer is cached in the default store so a dashboard reload (or a
 * Livewire re-render) never turns into a Data API call. Only plain scalars
 * are cached here — see GoogleAnalyticsReportingClientFactory for why the
 * package's own response cache is kept out of the database store.
 */
class TodayWebsiteVisits
{
    public const METRIC = 'sessions';

    /**
     * Ten minutes. Long enough that an admin refreshing the dashboard costs
     * nothing, short enough that the number still moves during the day.
     */
    public const CACHE_TTL_SECONDS = 600;

    /**
     * A failed call is remembered for one minute only — enough to stop a
     * misconfigured or unreachable API being hammered by every render, but
     * short enough that a fix shows up on the dashboard almost at once.
     */
    public const FAILURE_CACHE_TTL_SECONDS = 60;

    public function __construct(private readonly GoogleAnalyticsReportingClientFactory $clientFactory) {}

    /**
     * The number of sessions GA4 has recorded for today, or null when the
     * figure is unavailable: the integration is disabled or missing its
     * reporting credentials, the stored credentials cannot be parsed, or the
     * Data API call failed. A real zero is returned as 0, never as null.
     */
    public function sessions(): ?int
    {
        $setting = GoogleAnalyticsSetting::current();

        if (! $setting->enabled || blank($setting->property_id) || blank($setting->service_account_json)) {
            return null;
        }

        $cached = Cache::get($this->cacheKey($setting->property_id));

        if (is_array($cached) && array_key_exists('sessions', $cached)) {
            return $cached['sessions'];
        }

        $sessions = $this->fetch($setting);

        Cache::put(
            $this->cacheKey($setting->property_id),
            ['sessions' => $sessions],
            $sessions === null ? self::FAILURE_CACHE_TTL_SECONDS : self::CACHE_TTL_SECONDS,
        );

        return $sessions;
    }

    /**
     * Deterministic per property and per app-calendar day, so a stale figure
     * from yesterday can never be served as today's after midnight.
     */
    public function cacheKey(string $propertyId): string
    {
        return 'dashboard.ga4.today_sessions.'.$propertyId.'.'.now()->toDateString();
    }

    private function fetch(GoogleAnalyticsSetting $setting): ?int
    {
        $credentials = json_decode((string) $setting->service_account_json, true);

        if (! is_array($credentials)) {
            return null;
        }

        try {
            $response = $this->clientFactory->make($credentials)->runReport([
                'property' => "properties/{$setting->property_id}",
                'date_ranges' => [
                    (new DateRange)->setStartDate('today')->setEndDate('today'),
                ],
                'metrics' => [
                    (new Metric)->setName(self::METRIC),
                ],
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        // GA4 answers a dimensionless report with a single row; when the
        // property has no data for the range it may answer with none at all,
        // which is a genuine zero rather than a failure.
        foreach ($response->getRows() as $row) {
            foreach ($row->getMetricValues() as $metricValue) {
                return (int) $metricValue->getValue();
            }
        }

        return 0;
    }
}
