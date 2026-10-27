<?php

namespace Database\Factories;

use App\Models\TransportationSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportationSetting>
 *
 * The single row normally comes from the create-table migration, so tests
 * configure it with TransportationSetting::current()->update(...) rather than
 * creating a second one. This factory exists for the rare case that needs the
 * row built from scratch; it leaves the percentage unconfigured, which is the
 * state the migration seeds.
 */
class TransportationSettingFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'driver_commission_percentage' => null,
        ];
    }

    public function commission(string $percentage): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver_commission_percentage' => $percentage,
        ]);
    }
}
