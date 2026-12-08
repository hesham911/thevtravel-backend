<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * The journey booking limiter is raised for the local demonstration
 * environment only. These cases exist so the raised figures can never reach
 * a deployed environment unnoticed.
 */
class JourneyBookingRateLimitTest extends TestCase
{
    /** @return array<int, array{int, int}> the per-minute and per-day maximums */
    private function limits(): array
    {
        $request = Request::create('/api/public/journey-bookings', 'POST');
        $request->server->set('REMOTE_ADDR', '203.0.113.7');

        return array_map(
            fn ($limit): array => [$limit->maxAttempts, (int) round($limit->decaySeconds / 60)],
            RateLimiter::limiter('journey-booking')($request),
        );
    }

    public function test_deployed_environments_keep_the_operational_limits(): void
    {
        foreach (['production', 'staging', 'testing'] as $environment) {
            app()['env'] = $environment;

            $this->assertSame(
                [[10, 1], [60, 1440]],
                $this->limits(),
                "[{$environment}] must keep 10 per minute and 60 per day",
            );
        }
    }

    public function test_the_local_demonstration_environment_is_raised_but_still_bounded(): void
    {
        app()['env'] = 'local';

        $this->assertSame([[120, 1], [2000, 1440]], $this->limits());
    }
}
