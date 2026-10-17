<?php

namespace Database\Factories;

use App\Models\GoogleAnalyticsSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GoogleAnalyticsSetting>
 *
 * The one production row is created by the create-table migration, so this
 * factory exists for isolated coverage rather than for building application
 * state — tests use it to build a configured (or unconfigured) row without
 * depending on the production row's fixed id of 1.
 *
 * Every value here is fake. Nothing in this file is, or resembles, a real
 * credential.
 */
class GoogleAnalyticsSettingFactory extends Factory
{
    protected $model = GoogleAnalyticsSetting::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'enabled' => false,
            'measurement_id' => null,
            'api_secret' => null,
            'property_id' => null,
            'service_account_json' => null,
        ];
    }

    /**
     * Switched on with a plausible measurement ID — the pair the public
     * endpoint publishes, and nothing else.
     */
    public function configured(): static
    {
        return $this->state(fn (): array => [
            'enabled' => true,
            'measurement_id' => 'G-'.strtoupper(fake()->bothify('##########')),
            'api_secret' => fake()->regexify('[A-Za-z0-9_-]{22}'),
        ]);
    }

    /**
     * Additionally carries the server-side-only reporting credentials the
     * Data API needs. The JSON is structurally shaped like a service account
     * key file but holds no usable key.
     */
    public function withReportingCredentials(): static
    {
        return $this->state(fn (): array => [
            'property_id' => (string) fake()->numberBetween(100000000, 999999999),
            'service_account_json' => json_encode([
                'type' => 'service_account',
                'project_id' => fake()->slug(2),
                'private_key_id' => fake()->regexify('[a-f0-9]{40}'),
                'private_key' => 'not-a-real-key',
                'client_email' => fake()->unique()->safeEmail(),
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
