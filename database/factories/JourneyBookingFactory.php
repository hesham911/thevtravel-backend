<?php

namespace Database\Factories;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Support\Journeys\JourneyBookingReference;
use App\Support\Journeys\ReviewToken;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyBooking>
 */
class JourneyBookingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $travelDate = now()->addDays(fake()->numberBetween(5, 40))->toDateString();
        $adults = fake()->numberBetween(1, 4);
        $adultPrice = '3200.00';
        $total = bcmul($adultPrice, (string) $adults, 2);

        return [
            'reference' => JourneyBookingReference::generate(),
            'status' => JourneyBookingStatus::Pending,
            'source' => JourneyBooking::SOURCE_PUBLIC,
            'journey_id' => Journey::factory(),

            'customer_full_name' => fake()->name(),
            'customer_phone_country_code' => '+20',
            'customer_phone_number' => '10'.fake()->numerify('########'),
            'customer_phone_e164' => '+2010'.fake()->numerify('########'),
            'customer_email' => fake()->safeEmail(),
            'customer_notes' => null,

            'requested_travel_date' => $travelDate,
            'travel_date' => $travelDate,
            'adults_count' => $adults,
            'children_count' => 0,

            'original_price_amount' => $total,
            'original_base_adult_price' => $adultPrice,
            'original_priced_for_date' => $travelDate,
            'original_price_breakdown' => [
                'currency' => 'USD',
                'base_adult_price' => $adultPrice,
                'priced_for_date' => $travelDate,
                'adults_count' => $adults,
                'lines' => [[
                    'band' => 'adult',
                    'quantity' => $adults,
                    'unit_price' => $adultPrice,
                    'amount' => $total,
                ]],
                'policy' => [],
                'total' => $total,
            ],
            'currency' => 'USD',

            'review_token' => ReviewToken::generate(),
        ];
    }

    /**
     * Priced and ready for the confirming action.
     *
     * The crew is no longer here: the driver, the guide and their fees belong
     * to the departure, so a test that needs them crews the departure (see
     * JourneyDepartureFactory::crewed()).
     */
    public function readyToConfirm(): static
    {
        return $this->state(fn (array $attributes): array => []);
    }

    /**
     * On a real operation, crewed with one driver fee and one guide fee.
     *
     * Most of the lifecycle now needs this: confirming, completing and
     * recording a collection all read the crew from the departure, because
     * that is where one day's work and one day's obligations live. The
     * departure is created for this booking's own journey and date, which is
     * what the assignment rules require.
     */
    public function onCrewedDeparture(
        string $transportationFee = '20.00',
        string $guideFee = '40.00',
        ?Driver $driver = null,
        ?TourGuide $guide = null,
    ): static {
        return $this->state(fn (array $attributes): array => [
            'journey_departure_id' => fn (array $resolved): int => $this
                ->departureFor($resolved, $transportationFee, $guideFee, $driver, $guide)
                ->getKey(),
        ]);
    }

    /**
     * On an operation that has been performed, with the driver's single
     * earning frozen onto it.
     *
     * This is the fixture the settlement tests need: the driver ledger reads
     * `transportation_fee_earned_egp` from completed departures, so a booking
     * whose departure was never completed is correctly worth nothing to a
     * driver's account.
     */
    public function onCompletedDeparture(string $transportationFee = '20.00', ?Driver $driver = null): static
    {
        return $this->state(fn (array $attributes): array => [
            'journey_departure_id' => function (array $resolved) use ($transportationFee, $driver): int {
                $departure = $this->departureFor($resolved, $transportationFee, '40.00', $driver);

                $departure->forceFill([
                    'status' => JourneyDepartureStatus::Completed,
                    'completed_at' => now()->subHours(6),
                    'completed_driver_id' => $departure->driver_id,
                    'transportation_fee_earned_egp' => $transportationFee,
                ])->save();

                return $departure->getKey();
            },
        ]);
    }

    /**
     * The departure a booking of these attributes can legitimately be on:
     * same journey, same date.
     *
     * @param  array<string, mixed>  $resolved
     */
    private function departureFor(
        array $resolved,
        string $transportationFee,
        string $guideFee,
        ?Driver $driver = null,
        ?TourGuide $guide = null,
    ): JourneyDeparture {
        return JourneyDeparture::factory()
            ->crewed($transportationFee, $guideFee)
            ->create([
                'journey_id' => $resolved['journey_id'],
                'departure_date' => $resolved['travel_date'],
                ...($driver !== null ? ['driver_id' => $driver->getKey()] : []),
                ...($guide !== null ? ['tour_guide_id' => $guide->getKey()] : []),
            ]);
    }

    public function confirmed(): static
    {
        return $this->readyToConfirm()->state(fn (array $attributes): array => [
            'status' => JourneyBookingStatus::Confirmed,
            'final_price_amount' => $attributes['original_price_amount'],
            'confirmed_at' => now()->subDay(),
        ]);
    }

    /** Performed. The driver's earning is frozen on the departure, not here. */
    public function completed(): static
    {
        return $this->confirmed()->state(fn (array $attributes): array => [
            'status' => JourneyBookingStatus::Completed,
            'completed_at' => now()->subHours(6),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyBookingStatus::Cancelled,
            'cancelled_at' => now(),
            'cancellation_reason' => 'Customer changed their plans.',
            'cancelled_with_free_notice' => true,
        ]);
    }

    public function travellingOn(string $date): static
    {
        return $this->state(fn (array $attributes): array => [
            'requested_travel_date' => $date,
            'travel_date' => $date,
            'original_priced_for_date' => $date,
        ]);
    }

    /** A journey nobody has priced: "price on request" in the catalogue. */
    public function priceOnRequest(): static
    {
        return $this->state(fn (array $attributes): array => [
            'original_price_amount' => null,
            'original_base_adult_price' => null,
            'final_price_amount' => null,
        ]);
    }
}
