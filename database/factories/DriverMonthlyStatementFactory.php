<?php

namespace Database\Factories;

use App\Enums\Transportation\DriverStatementStatus;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DriverMonthlyStatement>
 */
class DriverMonthlyStatementFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'driver_id' => Driver::factory(),
            'year' => (int) now()->format('Y'),
            'month' => (int) now()->format('n'),
            'status' => DriverStatementStatus::Open,
            'closed_at' => null,
            'closed_by_admin_id' => null,
            'notes' => null,
        ];
    }

    public function forPeriod(Driver $driver, int $year, int $month): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver_id' => $driver->getKey(),
            'year' => $year,
            'month' => $month,
        ]);
    }

    public function closed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => DriverStatementStatus::Closed,
            'closed_at' => now(),
        ]);
    }
}
