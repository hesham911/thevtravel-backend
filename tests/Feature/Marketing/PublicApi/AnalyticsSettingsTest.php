<?php

namespace Tests\Feature\Marketing\PublicApi;

use App\Models\GoogleAnalyticsSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The public Google Analytics endpoint: unauthenticated, narrow, and never
 * leaking the server-side-only credentials (api_secret, property_id,
 * service_account_json) that live on the same row.
 */
class AnalyticsSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/public/marketing/analytics';

    public function test_the_endpoint_is_reachable_without_authentication(): void
    {
        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_the_single_row_is_seeded_by_the_migration(): void
    {
        $this->assertSame(1, GoogleAnalyticsSetting::query()->count());
        $this->assertDatabaseHas('google_analytics_settings', ['id' => 1, 'enabled' => false]);
    }

    public function test_the_default_unconfigured_row_reports_disabled_with_no_measurement_id(): void
    {
        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.measurement_id', null);
    }

    public function test_it_returns_enabled_and_measurement_id_once_configured(): void
    {
        GoogleAnalyticsSetting::current()->update(['enabled' => true, 'measurement_id' => 'G-ABC123']);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.measurement_id', 'G-ABC123');
    }

    public function test_it_returns_only_enabled_and_measurement_id_and_nothing_else(): void
    {
        GoogleAnalyticsSetting::current()->update(['enabled' => true, 'measurement_id' => 'G-ABC123']);

        $data = $this->getJson($this->url)->assertOk()->json('data');

        $this->assertSame(['enabled' => true, 'measurement_id' => 'G-ABC123'], $data);
    }

    /**
     * A measurement ID stored while the integration is switched off is still
     * reported alongside `enabled: false` — the frontend decides on `enabled`,
     * and the stored ID is never discarded by switching the toggle.
     */
    public function test_a_disabled_integration_reports_disabled(): void
    {
        GoogleAnalyticsSetting::current()->update(['enabled' => false, 'measurement_id' => 'G-ABC123']);

        $this->getJson($this->url)
            ->assertOk()
            ->assertJsonPath('data.enabled', false);

        $this->assertDatabaseHas('google_analytics_settings', [
            'id' => 1,
            'measurement_id' => 'G-ABC123',
            'enabled' => false,
        ]);
    }

    public function test_the_api_secret_and_reporting_credentials_are_never_exposed(): void
    {
        GoogleAnalyticsSetting::current()->update([
            'enabled' => true,
            'measurement_id' => 'G-ABC123',
            'api_secret' => 'super-secret-value',
            'property_id' => '550813326',
            'service_account_json' => '{"private_key":"should-never-leak"}',
        ]);

        $response = $this->getJson($this->url)->assertOk();

        $content = $response->getContent();
        $this->assertStringNotContainsString('super-secret-value', $content);
        $this->assertStringNotContainsString('550813326', $content);
        $this->assertStringNotContainsString('should-never-leak', $content);
        $this->assertArrayNotHasKey('api_secret', $response->json('data'));
        $this->assertArrayNotHasKey('property_id', $response->json('data'));
        $this->assertArrayNotHasKey('service_account_json', $response->json('data'));
    }

    // ─── Isolation from the website settings endpoint ────────────────────────

    public function test_analytics_does_not_appear_in_the_website_settings_endpoint(): void
    {
        GoogleAnalyticsSetting::current()->update(['enabled' => true, 'measurement_id' => 'G-ABC123']);

        $response = $this->getJson('/api/public/settings')->assertOk();

        $this->assertStringNotContainsString('G-ABC123', $response->getContent());
        $this->assertArrayNotHasKey('analytics', (array) $response->json('data'));
    }

    // ─── Factory ─────────────────────────────────────────────────────────────

    public function test_the_factory_builds_a_configured_row_without_real_credentials(): void
    {
        $setting = GoogleAnalyticsSetting::factory()->configured()->withReportingCredentials()->make();

        $this->assertTrue($setting->enabled);
        $this->assertMatchesRegularExpression('/^G-[A-Z0-9]+$/', (string) $setting->measurement_id);
        $this->assertMatchesRegularExpression('/^\d+$/', (string) $setting->property_id);
        $this->assertIsArray(json_decode((string) $setting->service_account_json, true));
    }
}
