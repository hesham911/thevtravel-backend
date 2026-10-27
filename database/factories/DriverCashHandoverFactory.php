<?php

namespace Database\Factories;

use App\Enums\Transportation\CashHandoverEntryType;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DriverCashHandover>
 */
class DriverCashHandoverFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'driver_id' => Driver::factory(),
            'entry_type' => CashHandoverEntryType::Handover,
            'amount_usd' => '100.00',
            'currency' => 'USD',
            'handed_over_at' => now(),
            'received_by_admin_id' => null,
            'reverses_handover_id' => null,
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

    public function amount(string $amount): static
    {
        return $this->state(fn (array $attributes): array => [
            'amount_usd' => $amount,
        ]);
    }

    public function handedOverAt(string $dateTime): static
    {
        return $this->state(fn (array $attributes): array => [
            'handed_over_at' => $dateTime,
        ]);
    }

    public function reversing(DriverCashHandover $handover): static
    {
        return $this->state(fn (array $attributes): array => [
            'entry_type' => CashHandoverEntryType::Reversal,
            'driver_id' => $handover->driver_id,
            'amount_usd' => $handover->amount_usd,
            'reverses_handover_id' => $handover->getKey(),
        ]);
    }
}
