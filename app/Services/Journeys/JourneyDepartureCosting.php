<?php

namespace App\Services\Journeys;

use App\DTOs\Journeys\JourneyDepartureEconomics;
use App\Enums\AgeBand;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\JourneyPricingSetting;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Illuminate\Support\Collection;

/**
 * What a departure costs and earns — the one place departure-level
 * profitability is calculated.
 *
 * It exists because a departure's cost is NOT the sum of its bookings'
 * costs. The vehicle and the guide are bought once for the van, however many
 * bookings are on it; only the permits and the lunches scale with heads.
 * Anything that added per-booking figures would over-count the two biggest
 * lines and report a loss on a perfectly profitable morning.
 *
 *   revenue = sum of each booking's own agreed price   (read, never recomputed)
 *   cost    = one vehicle + one guide + heads × (permit + lunch)
 *   profit  = revenue − cost
 *
 * The cost side is an estimate at today's rate and today's configured costs;
 * the revenue side is historical fact. They are reported as what they are,
 * side by side with the realised figures, because an estimate that quietly
 * becomes the accounting record makes every later margin report
 * unfalsifiable.
 *
 * Nothing here writes anything.
 */
class JourneyDepartureCosting
{
    /**
     * This departure's economics as it stands.
     *
     * Cancelled bookings are excluded throughout — from the head count, from
     * the vehicle decision and from the revenue. The van is sized and costed
     * for the people actually coming.
     */
    public function for(JourneyDeparture $departure): JourneyDepartureEconomics
    {
        $departure->loadMissing(['journey', 'bookings']);

        $bookings = $departure->eligibleBookings();
        $passengers = $departure->passengerCount();
        $vehicle = $departure->operationalVehicle();

        $revenue = Money::ZERO;
        $legacyPriced = 0;

        foreach ($bookings as $booking) {
            // The customer's own figure: the agreed price if one has been
            // agreed, the backend's original quote until then. Never
            // re-derived from the journey's current costs.
            $revenue = Money::add($revenue, $booking->payablePrice());

            if (! $booking->usesCostBasedPricing()) {
                $legacyPriced++;
            }
        }

        $rate = JourneyPricingSetting::egpPerUsd();
        $estimatedEgp = $vehicle === null || $passengers < 1
            ? null
            : $this->estimateCostEgp($departure->journey, $vehicle, $passengers, $bookings);

        $actualEgp = $departure->actualCostEgp();

        return new JourneyDepartureEconomics(
            passengerCount: $passengers,
            bookingCount: $bookings->count(),
            vehicle: $vehicle,
            vehicleCapacity: $vehicle?->maxCapacity(),
            revenueUsd: $revenue,
            estimatedCostEgp: $estimatedEgp,
            estimatedCostUsd: $estimatedEgp === null || $rate === null
                ? null
                : Money::of(Egp::toUsd($estimatedEgp, $rate)),
            actualCostEgp: $actualEgp,
            actualCostUsd: $actualEgp === null || $departure->actual_egp_per_usd === null
                ? null
                : Money::of(Egp::toUsd($actualEgp, $departure->actual_egp_per_usd)),
            egpPerUsd: $rate,
            legacyPricedBookingCount: $legacyPriced,
            warnings: $this->warnings($departure, $passengers),
            actualEgpPerUsd: $departure->actual_egp_per_usd,
        );
    }

    /**
     * What this departure would cost and earn if one more booking were put
     * on it — calculated BEFORE the merge, so an administrator sees the
     * vehicle upgrade and its effect on profit while they can still decide
     * against it.
     *
     * A hypothetical. Nothing is written and nothing is assigned.
     *
     * @return array{
     *     passengers_before: int,
     *     passengers_after: int,
     *     vehicle_before: VehicleCategory|null,
     *     vehicle_after: VehicleCategory|null,
     *     vehicle_changes: bool,
     *     profit_before: string|null,
     *     profit_after: string|null,
     *     cost_after_egp: string|null,
     *     revenue_after: string,
     *     loss_after: bool,
     * }
     */
    public function projectWith(JourneyDeparture $departure, JourneyBooking $booking): array
    {
        $current = $this->for($departure);

        $passengersAfter = $current->passengerCount + $booking->total_travellers;
        $vehicleAfter = $passengersAfter <= VehicleCategory::Minibus->maxCapacity()
            ? VehicleCategory::forGroupSize($passengersAfter)
            : null;

        $revenueAfter = Money::add($current->revenueUsd, $booking->payablePrice());
        $rate = JourneyPricingSetting::egpPerUsd();

        $costAfterEgp = $vehicleAfter === null
            ? null
            : $this->estimateCostEgp($departure->journey, $vehicleAfter, $passengersAfter, $departure->eligibleBookings()->push($booking));

        $costAfterUsd = $costAfterEgp === null || $rate === null
            ? null
            : Money::of(Egp::toUsd($costAfterEgp, $rate));

        return [
            'passengers_before' => $current->passengerCount,
            'passengers_after' => $passengersAfter,
            'vehicle_before' => $current->vehicle,
            'vehicle_after' => $vehicleAfter,
            'vehicle_changes' => $current->vehicle !== $vehicleAfter,
            'profit_before' => $current->estimatedProfitUsd(),
            'profit_after' => $costAfterUsd === null ? null : Money::subtract($revenueAfter, $costAfterUsd),
            'cost_after_egp' => $costAfterEgp,
            'revenue_after' => $revenueAfter,
            'loss_after' => $costAfterUsd !== null && Money::isNegative(Money::subtract($revenueAfter, $costAfterUsd)),
        ];
    }

    /**
     * One vehicle, one guide, and the per-head costs in proportion — read
     * from the journey's configured costs.
     *
     * Null when any of the four is not configured. Not zero: a departure
     * costed at nothing shows a spectacular profit, and an operator would
     * act on it.
     */
    public function estimateCostEgp(Journey $journey, VehicleCategory $vehicle, int $passengers, ?Collection $bookings = null): ?string
    {
        $vehicleCost = Egp::parse($journey->{$vehicle->costColumn()});
        $guideCost = $journey->operating_cost_items === null ? Egp::parse($journey->guide_cost_egp) : '0.00';
        $permit = $journey->operating_cost_items === null ? Egp::parse($journey->permit_cost_per_traveler_egp) : '0.00';
        $meal = $journey->operating_cost_items === null ? Egp::parse($journey->meal_cost_per_traveler_egp) : '0.00';

        if ($vehicleCost === null || $guideCost === null || $permit === null || $meal === null) {
            return null;
        }

        $extra = '0.00';
        $departureLines = [];
        if (($journey->operating_cost_items || $journey->expense_components || $journey->booking_options) && $bookings === null) {
            return null;
        }
        foreach ($bookings ?? [] as $booking) {
            try {
                $children = $booking->original_price_breakdown['category_counts']['children']
                    ?? $booking->children->filter(fn ($child): bool => $child->age_band === AgeBand::Child)->count();
                $lines = app(JourneyExtras::class)->lines($journey, $booking->total_travellers, $booking->adults_count + $booking->children->filter(fn ($child): bool => $child->age_band === AgeBand::Adult)->count(), $children,
                    $booking->original_price_breakdown['selected_options']
                        ?? $booking->original_price_breakdown['selected_option']
                        ?? null);
            } catch (JourneyBookingException) {
                return null;
            }
            foreach ($lines as $line) {
                if ($line['basis'] === 'per_departure') {
                    if (isset($departureLines[$line['key']])) {
                        continue;
                    }
                    $departureLines[$line['key']] = true;
                }
                $extra = Egp::add($extra, $line['total_egp']);
            }
        }

        return Egp::add(
            $extra,
            $vehicleCost,
            $guideCost,
            Egp::times(Egp::add($permit, $meal), $passengers),
        );
    }

    /**
     * What an operator needs told about this departure, in words. Warnings
     * describe; they never change a vehicle, a price or a status.
     *
     * @return list<string>
     */
    private function warnings(JourneyDeparture $departure, int $passengers): array
    {
        $warnings = [];

        if ($departure->hasActualCosts() && $departure->actual_egp_per_usd === null) {
            $warnings[] = __('admin.journey_departures.actual_fx_reconciliation');
        }

        if ($departure->isVehicleUndersized()) {
            $warnings[] = __('admin.journey_departures.vehicle_undersized_warning', [
                'capacity' => (int) $departure->vehicle_category?->maxCapacity(),
                'passengers' => $passengers,
            ]);
        }

        if ($departure->needsReview() && filled($departure->review_reason)) {
            $warnings[] = (string) $departure->review_reason;
        }

        return $warnings;
    }

    /**
     * Whether the journey can cost a departure of this size at all — asked
     * before showing a figure, so "not estimable" is distinguishable from
     * "estimated at zero".
     */
    public function canEstimate(Journey $journey, int $passengers): bool
    {
        if ($passengers < 1 || $passengers > VehicleCategory::Minibus->maxCapacity()) {
            return false;
        }

        try {
            $vehicle = JourneyBookingType::Group->vehicleFor(max($passengers, JourneyBookingType::Group->minTravelers()));
        } catch (JourneyBookingException) {
            return false;
        }

        return $this->estimateCostEgp($journey, $vehicle, $passengers) !== null
            && JourneyPricingSetting::isExchangeRateConfigured();
    }
}
