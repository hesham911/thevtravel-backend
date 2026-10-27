<?php

namespace Database\Factories;

use App\Enums\Transportation\RefundFundingSource;
use App\Models\Driver;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TransportationCollectionRefund>
 */
class TransportationCollectionRefundFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'transportation_customer_collection_id' => TransportationCustomerCollection::factory(),
            'driver_id' => Driver::factory(),
            'amount_usd' => '45.00',
            'currency' => 'USD',
            'funded_by' => RefundFundingSource::DriverCash,
            'refunded_at' => now(),
            'recorded_by_admin_id' => null,
            'reference' => null,
            'notes' => 'Refunded in cash at the hotel.',
        ];
    }

    public function forCollection(TransportationCustomerCollection $collection): static
    {
        return $this->state(fn (array $attributes): array => [
            'transportation_customer_collection_id' => $collection->getKey(),
            'driver_id' => $collection->driver_id,
            'amount_usd' => $collection->amount_usd,
        ]);
    }

    public function companyFunded(): static
    {
        return $this->state(fn (array $attributes): array => [
            'funded_by' => RefundFundingSource::Company,
        ]);
    }
}
