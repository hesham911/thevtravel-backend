<?php

namespace Database\Factories;

use App\Enums\Journeys\CollectionRecipient;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Support\Transportation\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyCustomerCollection>
 */
class JourneyCustomerCollectionFactory extends Factory
{
    /**
     * One payment, taken by a driver.
     *
     * A driver receipt by default because that is the case with
     * consequences: the company's cash is in somebody else's pocket until it
     * is handed over, so the driver is explicit here rather than implied by
     * a column default.
     *
     * Always USD: the customer's agreement is in dollars and so is what they
     * hand over. The provider side of the operation is EGP and never meets
     * this table.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journey_booking_id' => JourneyBooking::factory()->completed(),
            'received_by' => CollectionRecipient::Driver,
            'driver_id' => Driver::factory(),
            'amount' => '3200.00',
            'currency' => Money::CURRENCY,
            'collected_at' => now()->subDay(),
            'payment_reference' => null,
            // Null on purpose: without a key nothing is deduplicated, which
            // is what keeps two genuine equal instalments as two.
            'idempotency_key' => null,
            'notes' => null,
        ];
    }

    /**
     * Money paid into the office.
     *
     * Creates no driver debt at all, which is the whole reason the recipient
     * is a stored fact rather than inferred from the departure — and there
     * is no driver on the row, because a bank transfer has nobody holding
     * it.
     */
    public function receivedByCompany(): static
    {
        return $this->state(fn (array $attributes): array => [
            'received_by' => CollectionRecipient::Company,
            'driver_id' => null,
        ]);
    }

    /** One instalment of a larger balance: a deposit, not the whole fare. */
    public function instalment(string $amount): static
    {
        return $this->state(fn (array $attributes): array => ['amount' => $amount]);
    }
}
