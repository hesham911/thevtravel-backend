<?php

namespace Database\Factories;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Support\Journeys\JourneyDepartureReference;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyDeparture>
 */
class JourneyDepartureFactory extends Factory
{
    protected $model = JourneyDeparture::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'reference' => JourneyDepartureReference::generate(),
            'status' => JourneyDepartureStatus::Planned,
            'journey_id' => Journey::factory()->withOperatingCosts(),
            'departure_date' => now()->addDays(14)->toDateString(),
            // No vehicle: a departure with no bookings has no party to size
            // one for, and the real create action leaves it null too.
            'vehicle_category' => null,
        ];
    }

    /**
     * Keeps a crewed fixture's journey consistent with it.
     *
     * A departure that has agreed a fee with a guide is a departure whose
     * journey includes a guide's service — otherwise the fixture asserts an
     * obligation the business does not owe, which the actions now rightly
     * refuse. Some fixtures build the journey themselves without a guide
     * expense, so the service is configured here rather than restated in
     * every test, by the same stable key the journey factory uses.
     */
    public function configure(): static
    {
        return $this->afterCreating(function (JourneyDeparture $departure): void {
            if ($departure->agreed_guide_fee_egp === null) {
                return;
            }

            $journey = $departure->journey;

            if ($journey === null || $journey->guide_service_item_key !== null) {
                return;
            }

            $items = $journey->operating_cost_items ?? [];
            $keys = array_column($items, 'key');

            if (! in_array('item_guide', $keys, true)) {
                $items[] = JourneyFactory::expense('item_guide', 'Tour guide', '3000.00', 'per_departure');
            }

            $journey->forceFill([
                'operating_cost_items' => $items,
                'guide_service_item_key' => 'item_guide',
            ])->save();
        });
    }

    public function confirmed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyDepartureStatus::Confirmed,
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => JourneyDepartureStatus::Cancelled,
        ]);
    }

    /**
     * A driver and a guide on the departure, each with the fixed fee agreed
     * for it — one of each, whatever number of bookings travel on it.
     *
     * Both fees are in EGP. The transportation fee is ONE combined figure
     * covering the vehicle and the day's driving, not a driver wage with a
     * vehicle cost beside it, so the fixtures here cannot express a split the
     * business does not make.
     */
    public function crewed(string $transportationFee = '400.00', string $guideFee = '600.00'): static
    {
        return $this->state(fn (array $attributes): array => [
            'driver_id' => Driver::factory(),
            'agreed_transportation_fee_egp' => $transportationFee,
            'tour_guide_id' => TourGuide::factory(),
            'agreed_guide_fee_egp' => $guideFee,
        ]);
    }

    /**
     * Performed, with the driver and the single combined transportation fee
     * frozen onto it.
     *
     * Crewed first, because a departure cannot have run without somebody
     * driving it and the frozen earning has to come from an agreed fee.
     */
    public function completed(): static
    {
        return $this->crewed()->state(fn (array $attributes): array => [
            'status' => JourneyDepartureStatus::Completed,
            'completed_at' => now()->subHours(6),
            'completed_driver_id' => $attributes['driver_id'] ?? Driver::factory(),
            'transportation_fee_earned_egp' => $attributes['agreed_transportation_fee_egp'] ?? '400.00',
        ]);
    }

    public function on(string $date): static
    {
        return $this->state(fn (array $attributes): array => ['departure_date' => $date]);
    }
}
