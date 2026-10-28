<?php

namespace Tests\Feature\Locations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The geocoding proxy the transfer booking form's location picker uses.
 *
 * Every provider response here is faked. Calling a public geocoding service
 * from a test suite would be a usage-policy violation and a flaky test at
 * once, so `Http::preventStrayRequests()` makes any real call a failure
 * rather than a surprise.
 */
class LocationLookupApiTest extends TestCase
{
    private const SEARCH = '/api/public/locations/search';

    private const REVERSE = '/api/public/locations/reverse';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        // A cached answer and a spent rate-limit budget both leak between
        // tests, and both would mask a real failure.
        Cache::flush();
        RateLimiter::clear('geocoding:provider');

        config()->set('geocoding.base_url', 'https://nominatim.test');
        config()->set('geocoding.country_codes', 'eg');
        config()->set('geocoding.contact_email', 'ops@example.test');
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function fakeSearch(array $rows): void
    {
        Http::fake(['nominatim.test/search*' => Http::response($rows)]);
    }

    /** @param  array<string, mixed>  $row */
    private function fakeReverse(array $row): void
    {
        Http::fake(['nominatim.test/reverse*' => Http::response($row)]);
    }

    // ── Search ──────────────────────────────────────────────────────────────

    public function test_a_search_returns_places_in_the_shape_the_picker_reads(): void
    {
        $this->fakeSearch([
            ['display_name' => 'Four Seasons Nile Plaza, Cairo, Egypt', 'lat' => '30.0356', 'lon' => '31.2290'],
            ['display_name' => 'Nile Ritz-Carlton, Cairo, Egypt', 'lat' => '30.0444', 'lon' => '31.2357'],
        ]);

        $response = $this->getJson(self::SEARCH.'?q=nile');

        $response->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.address', 'Four Seasons Nile Plaza, Cairo, Egypt')
            ->assertJsonPath('0.latitude', 30.0356)
            ->assertJsonPath('0.longitude', 31.229);

        // A bare array, not the application's success/data envelope: the
        // frontend's location adapter was written against this shape.
        $this->assertIsArray($response->json());
        $this->assertArrayNotHasKey('data', $response->json());
    }

    public function test_the_search_is_biased_to_the_configured_country_and_asks_in_the_request_language(): void
    {
        $this->fakeSearch([]);

        $this->getJson(self::SEARCH.'?q=cairo&lang=fr')->assertOk();

        Http::assertSent(function ($request): bool {
            return str_contains($request->url(), 'countrycodes=eg')
                && str_contains($request->url(), 'q=cairo')
                && $request->header('Accept-Language')[0] === 'fr'
                // The provider's usage policy requires an identifying agent
                // with a contact address.
                && str_contains($request->header('User-Agent')[0], 'ops@example.test');
        });
    }

    public function test_rows_without_a_usable_address_or_coordinate_are_dropped(): void
    {
        $this->fakeSearch([
            ['display_name' => '', 'lat' => '30.0', 'lon' => '31.0'],
            ['display_name' => 'No coordinates', 'lat' => null, 'lon' => null],
            ['display_name' => 'Off the globe', 'lat' => '120.0', 'lon' => '31.0'],
            ['display_name' => 'Giza Pyramids, Egypt', 'lat' => '29.9792', 'lon' => '31.1342'],
        ]);

        $this->getJson(self::SEARCH.'?q=giza')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.address', 'Giza Pyramids, Egypt');
    }

    public function test_no_matching_place_is_an_empty_list_and_not_an_error(): void
    {
        $this->fakeSearch([]);

        $this->getJson(self::SEARCH.'?q=qwertyuiop')
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_a_query_shorter_than_three_characters_is_rejected_without_calling_the_provider(): void
    {
        Http::fake();

        $this->getJson(self::SEARCH.'?q=ca')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['q']);

        Http::assertNothingSent();
    }

    public function test_the_results_are_capped_at_the_configured_maximum(): void
    {
        config()->set('geocoding.max_results', 3);

        $this->fakeSearch(array_map(
            fn (int $i): array => ['display_name' => "Place {$i}, Egypt", 'lat' => '30.0', 'lon' => '31.0'],
            range(1, 10),
        ));

        $this->getJson(self::SEARCH.'?q=place')->assertOk()->assertJsonCount(3);
    }

    // ── Reverse ─────────────────────────────────────────────────────────────

    public function test_a_reverse_lookup_returns_the_address_at_a_point(): void
    {
        $this->fakeReverse(['display_name' => 'Tahrir Square, Cairo, Egypt', 'lat' => '30.0444', 'lon' => '31.2357']);

        $this->getJson(self::REVERSE.'?latitude=30.0444&longitude=31.2357')
            ->assertOk()
            ->assertJsonPath('address', 'Tahrir Square, Cairo, Egypt')
            ->assertJsonPath('latitude', 30.0444);
    }

    /**
     * A point in the desert has coordinates and no address. That is a real
     * answer — the picker shows "address unavailable" for it — so it is a
     * 200 with a null address rather than a 404 that would read as a broken
     * endpoint.
     */
    public function test_a_point_with_no_known_address_answers_a_null_address(): void
    {
        $this->fakeReverse(['error' => 'Unable to geocode']);

        $this->getJson(self::REVERSE.'?latitude=25.0&longitude=27.0')
            ->assertOk()
            ->assertJsonPath('address', null);
    }

    public function test_a_coordinate_off_the_globe_is_rejected(): void
    {
        Http::fake();

        $this->getJson(self::REVERSE.'?latitude=120&longitude=31')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['latitude']);

        $this->getJson(self::REVERSE.'?latitude=30')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['longitude']);

        Http::assertNothingSent();
    }

    // ── Failure and politeness ──────────────────────────────────────────────

    /**
     * "The lookup service is down" and "there is no such place" are
     * different answers, and the picker shows a different state for each.
     * Collapsing them would tell a guest their hotel does not exist whenever
     * the provider hiccups.
     */
    public function test_a_provider_failure_answers_503_rather_than_an_empty_list(): void
    {
        Http::fake(['nominatim.test/*' => Http::response('nope', 502)]);

        $this->getJson(self::SEARCH.'?q=cairo')
            ->assertStatus(503)
            ->assertJsonPath('message', __('api.locations.unavailable'));
    }

    public function test_an_unreachable_provider_answers_503(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->getJson(self::SEARCH.'?q=cairo')->assertStatus(503);
    }

    public function test_no_provider_configured_answers_503_and_calls_nothing(): void
    {
        config()->set('geocoding.base_url', '');
        Http::fake();

        $this->getJson(self::SEARCH.'?q=cairo')->assertStatus(503);

        Http::assertNothingSent();
    }

    /**
     * The provider's usage policy asks for caching, and a repeated lookup is
     * the common case: two guests searching "Cairo airport" must cost one
     * request, not two.
     */
    public function test_an_identical_lookup_is_served_from_the_cache(): void
    {
        $this->fakeSearch([['display_name' => 'Cairo Airport, Egypt', 'lat' => '30.1219', 'lon' => '31.4056']]);

        $this->getJson(self::SEARCH.'?q=cairo airport')->assertOk();
        $this->getJson(self::SEARCH.'?q=cairo airport')->assertOk()->assertJsonCount(1);

        Http::assertSentCount(1);
    }

    /**
     * The provider's own budget is spent globally, not per visitor, and a
     * burst must degrade politely rather than get the host blocked. A cached
     * answer still has to be served — it costs the provider nothing.
     */
    public function test_the_provider_budget_is_enforced_and_never_blocks_a_cached_answer(): void
    {
        config()->set('geocoding.provider_requests_per_minute', 1);

        $this->fakeSearch([['display_name' => 'Luxor, Egypt', 'lat' => '25.6872', 'lon' => '32.6396']]);

        $this->getJson(self::SEARCH.'?q=luxor')->assertOk();
        // A different query needs a request the budget no longer allows.
        $this->getJson(self::SEARCH.'?q=aswan')->assertStatus(503);
        // The first one is cached, so it is still answered.
        $this->getJson(self::SEARCH.'?q=luxor')->assertOk()->assertJsonCount(1);

        Http::assertSentCount(1);
    }

    public function test_the_endpoints_need_no_authentication(): void
    {
        $this->fakeSearch([]);

        $this->getJson(self::SEARCH.'?q=cairo')->assertOk();
    }
}
