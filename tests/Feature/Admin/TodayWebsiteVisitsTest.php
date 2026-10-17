<?php

namespace Tests\Feature\Admin;

use App\Models\GoogleAnalyticsSetting;
use App\Services\Analytics\GoogleAnalyticsReportingClientFactory;
use App\Services\Analytics\TodayWebsiteVisits;
use Google\Analytics\Data\V1beta\DateRange;
use Google\Analytics\Data\V1beta\Metric;
use Google\Analytics\Data\V1beta\MetricValue;
use Google\Analytics\Data\V1beta\Row;
use Google\Analytics\Data\V1beta\RunReportResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Mockery\MockInterface;
use RuntimeException;
use Spatie\Analytics\AnalyticsClient;
use Tests\TestCase;

/**
 * The dashboard's "Visits Today" source. Google is never contacted: the
 * reporting client is replaced with a fake that either answers a canned
 * GA4 response or throws, and the tests pin what the service does with it.
 */
class TodayWebsiteVisitsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-09-16 10:30:00', config('app.timezone')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function configureReporting(): GoogleAnalyticsSetting
    {
        GoogleAnalyticsSetting::current()->update(
            GoogleAnalyticsSetting::factory()->configured()->withReportingCredentials()->raw(),
        );

        return GoogleAnalyticsSetting::current();
    }

    private function response(?string $sessions): RunReportResponse
    {
        if ($sessions === null) {
            return new RunReportResponse;
        }

        return new RunReportResponse([
            'rows' => [
                new Row(['metric_values' => [new MetricValue(['value' => $sessions])]]),
            ],
        ]);
    }

    /**
     * Installs a fake reporting client. `$reports` are the successive
     * answers to runReport(): a RunReportResponse, or a Throwable to raise.
     *
     * @param  array<int, RunReportResponse|\Throwable>  $reports
     */
    private function fakeClient(array $reports, int $expectedCalls): MockInterface
    {
        $client = \Mockery::mock(AnalyticsClient::class);
        $client->shouldReceive('runReport')
            ->times($expectedCalls)
            ->andReturnUsing(function () use (&$reports): RunReportResponse {
                $report = array_shift($reports);

                if ($report instanceof \Throwable) {
                    throw $report;
                }

                return $report;
            });

        $this->mock(GoogleAnalyticsReportingClientFactory::class)
            ->shouldReceive('make')
            ->times($expectedCalls)
            ->andReturn($client);

        return $client;
    }

    private function service(): TodayWebsiteVisits
    {
        return app(TodayWebsiteVisits::class);
    }

    // ─── Configuration gates ─────────────────────────────────────────────────

    public function test_the_default_unconfigured_integration_is_unavailable_without_touching_google(): void
    {
        $this->mock(GoogleAnalyticsReportingClientFactory::class)->shouldNotReceive('make');

        $this->assertNull($this->service()->sessions());
    }

    public function test_a_disabled_integration_is_unavailable_even_when_fully_credentialed(): void
    {
        $this->configureReporting();
        GoogleAnalyticsSetting::current()->update(['enabled' => false]);
        $this->mock(GoogleAnalyticsReportingClientFactory::class)->shouldNotReceive('make');

        $this->assertNull($this->service()->sessions());
    }

    public function test_a_missing_property_id_is_unavailable(): void
    {
        $this->configureReporting();
        GoogleAnalyticsSetting::current()->update(['property_id' => null]);
        $this->mock(GoogleAnalyticsReportingClientFactory::class)->shouldNotReceive('make');

        $this->assertNull($this->service()->sessions());
    }

    public function test_missing_service_account_credentials_are_unavailable(): void
    {
        $this->configureReporting();
        GoogleAnalyticsSetting::current()->update(['service_account_json' => null]);
        $this->mock(GoogleAnalyticsReportingClientFactory::class)->shouldNotReceive('make');

        $this->assertNull($this->service()->sessions());
    }

    public function test_unparseable_service_account_json_is_unavailable(): void
    {
        $this->configureReporting();
        GoogleAnalyticsSetting::current()->update(['service_account_json' => 'this is not json']);
        $this->mock(GoogleAnalyticsReportingClientFactory::class)->shouldNotReceive('make');

        $this->assertNull($this->service()->sessions());
    }

    // ─── Successful reads ────────────────────────────────────────────────────

    public function test_a_configured_integration_returns_todays_sessions(): void
    {
        $this->configureReporting();
        $this->fakeClient([$this->response('137')], expectedCalls: 1);

        $this->assertSame(137, $this->service()->sessions());
    }

    public function test_a_real_zero_from_google_stays_zero_not_unavailable(): void
    {
        $this->configureReporting();
        $this->fakeClient([$this->response('0')], expectedCalls: 1);

        $this->assertSame(0, $this->service()->sessions());
    }

    public function test_an_empty_report_is_a_real_zero(): void
    {
        $this->configureReporting();
        $this->fakeClient([$this->response(null)], expectedCalls: 1);

        $this->assertSame(0, $this->service()->sessions());
    }

    public function test_the_report_asks_for_the_sessions_metric_over_the_propertys_today(): void
    {
        $setting = $this->configureReporting();

        $client = \Mockery::mock(AnalyticsClient::class);
        $client->shouldReceive('runReport')
            ->once()
            ->withArgs(function (array $request) use ($setting): bool {
                /** @var DateRange $range */
                $range = $request['date_ranges'][0];
                /** @var Metric $metric */
                $metric = $request['metrics'][0];

                return $request['property'] === "properties/{$setting->property_id}"
                    && $range->getStartDate() === 'today'
                    && $range->getEndDate() === 'today'
                    && count($request['metrics']) === 1
                    && $metric->getName() === TodayWebsiteVisits::METRIC;
            })
            ->andReturn($this->response('5'));

        $this->mock(GoogleAnalyticsReportingClientFactory::class)
            ->shouldReceive('make')
            ->once()
            ->andReturn($client);

        $this->assertSame(5, $this->service()->sessions());
    }

    // ─── Failure safety ──────────────────────────────────────────────────────

    public function test_a_failing_api_call_is_reported_and_returns_unavailable_instead_of_throwing(): void
    {
        $this->configureReporting();
        $this->fakeClient([new RuntimeException('GA4 timed out')], expectedCalls: 1);

        $this->assertNull($this->service()->sessions());
    }

    public function test_a_client_that_cannot_be_built_returns_unavailable(): void
    {
        $this->configureReporting();
        $this->mock(GoogleAnalyticsReportingClientFactory::class)
            ->shouldReceive('make')
            ->once()
            ->andThrow(new RuntimeException('bad key'));

        $this->assertNull($this->service()->sessions());
    }

    // ─── Caching ─────────────────────────────────────────────────────────────

    public function test_a_successful_read_is_cached_so_repeated_calls_do_not_hit_google(): void
    {
        $this->configureReporting();
        $this->fakeClient([$this->response('20')], expectedCalls: 1);

        $service = $this->service();

        $this->assertSame(20, $service->sessions());
        $this->assertSame(20, $service->sessions());
        $this->assertSame(20, $this->service()->sessions());
    }

    public function test_a_cached_zero_is_served_as_zero(): void
    {
        $this->configureReporting();
        $this->fakeClient([$this->response('0')], expectedCalls: 1);

        $this->assertSame(0, $this->service()->sessions());
        $this->assertSame(0, $this->service()->sessions());
    }

    public function test_the_cache_key_is_scoped_to_the_property_and_the_day(): void
    {
        $setting = $this->configureReporting();
        $this->fakeClient([$this->response('7')], expectedCalls: 1);

        $this->service()->sessions();

        $key = $this->service()->cacheKey($setting->property_id);

        $this->assertStringContainsString($setting->property_id, $key);
        $this->assertStringContainsString('2026-09-16', $key);
        $this->assertSame(['sessions' => 7], Cache::get($key));
    }

    public function test_a_successful_read_expires_after_ten_minutes(): void
    {
        $this->configureReporting();
        $this->fakeClient([$this->response('7'), $this->response('9')], expectedCalls: 2);

        $this->assertSame(7, $this->service()->sessions());

        Carbon::setTestNow(now()->addSeconds(TodayWebsiteVisits::CACHE_TTL_SECONDS - 1));
        $this->assertSame(7, $this->service()->sessions());

        Carbon::setTestNow(now()->addSeconds(2));
        $this->assertSame(9, $this->service()->sessions());
    }

    public function test_a_failure_is_cached_only_briefly(): void
    {
        $this->configureReporting();
        $this->fakeClient([new RuntimeException('down'), $this->response('3')], expectedCalls: 2);

        $service = $this->service();

        // The failure is remembered: the second call does not retry Google...
        $this->assertNull($service->sessions());
        $this->assertNull($service->sessions());

        // ...but only for a minute, after which a fresh read succeeds.
        Carbon::setTestNow(now()->addSeconds(TodayWebsiteVisits::FAILURE_CACHE_TTL_SECONDS + 1));
        $this->assertSame(3, $service->sessions());
    }

    public function test_a_new_day_is_not_served_yesterdays_figure(): void
    {
        $this->configureReporting();
        $this->fakeClient([$this->response('50'), $this->response('1')], expectedCalls: 2);

        $this->assertSame(50, $this->service()->sessions());

        Carbon::setTestNow(Carbon::parse('2026-09-17 00:00:30', config('app.timezone')));
        $this->assertSame(1, $this->service()->sessions());
    }
}
