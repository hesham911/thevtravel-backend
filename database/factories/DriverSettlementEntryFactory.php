<?php

namespace Database\Factories;

use App\Enums\Transportation\SettlementEntryType;
use App\Models\Driver;
use App\Models\DriverSettlementEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DriverSettlementEntry>
 */
class DriverSettlementEntryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'driver_id' => Driver::factory(),
            'entry_type' => SettlementEntryType::Offset,
            'amount_usd' => '50.00',
            'currency' => 'USD',
            'settled_at' => now(),
            'recorded_by_admin_id' => null,
            'reverses_entry_id' => null,
            'driver_monthly_statement_id' => null,
            'reference' => null,
            'idempotency_key' => null,
            'notes' => null,
        ];
    }

    public function forDriver(Driver $driver): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver_id' => $driver->getKey(),
        ]);
    }

    public function ofType(SettlementEntryType $type): static
    {
        return $this->state(fn (array $attributes): array => [
            'entry_type' => $type,
        ]);
    }

    public function amount(string $amount): static
    {
        return $this->state(fn (array $attributes): array => [
            'amount_usd' => $amount,
        ]);
    }

    public function settledAt(string $dateTime): static
    {
        return $this->state(fn (array $attributes): array => [
            'settled_at' => $dateTime,
        ]);
    }
}
