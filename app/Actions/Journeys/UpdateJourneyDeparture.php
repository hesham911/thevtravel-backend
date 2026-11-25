<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyDeparture;
use App\Support\Pricing\Egp;
use Illuminate\Support\Facades\DB;

/**
 * The operational edits an administrator makes to a departure: which vehicle
 * is really going out, what it really cost, and where the departure stands.
 *
 * Grouped into one action because they share one invariant — none of them
 * may touch a customer. Changing a vehicle, recording what the van cost or
 * cancelling the departure writes nothing to any booking: no price, no
 * discount, no status. A customer is repriced only through the booking's own
 * recorded override action, by somebody who decided to and said why.
 *
 * Authorization is checked here and not only in Filament, so a crafted
 * Livewire request meets the same rules a click does.
 */
class UpdateJourneyDeparture
{
    /**
     * Records the vehicle actually going out.
     *
     * Validated against the party on board rather than against the party the
     * booking sizes imply: an administrator may hire a LARGER vehicle than
     * needed for any reason they like — luggage, a wheelchair, two groups
     * who asked not to be squeezed — and this does not second-guess that.
     * What it refuses is a vehicle too small for the people booked on it,
     * and a private car on a shared departure.
     */
    public function setVehicle(Admin $admin, JourneyDeparture $departure, ?VehicleCategory $vehicle): JourneyDeparture
    {
        return DB::transaction(function () use ($admin, $departure, $vehicle): JourneyDeparture {
            $departure->refreshForUpdate();
            $this->assertCanManage($admin, $departure);

            $passengers = $departure->passengerCount();

            if ($vehicle !== null) {
                if ($vehicle === VehicleCategory::PrivateCar) {
                    throw JourneyDepartureException::vehicleNotForGroups();
                }

                if ($passengers > $vehicle->maxCapacity()) {
                    throw JourneyDepartureException::vehicleTooSmall($passengers, $vehicle->maxCapacity());
                }
            }

            $previous = $departure->vehicle_category;

            $departure->forceFill([
                'vehicle_category' => $vehicle?->value,
                'updated_by_admin_id' => $admin->getKey(),
                // Recording a vehicle that fits answers the question the flag was
                // asking, so the flag goes with it — but only when it was raised
                // about the vehicle.
                ...($previous !== null && $vehicle !== null && $passengers <= $vehicle->maxCapacity()
                    ? ['needs_review_at' => null, 'review_reason' => null]
                    : []),
            ])->save();

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'previous_vehicle' => $previous?->value,
                    'new_vehicle' => $vehicle?->value,
                    'passengers' => $passengers,
                ])
                ->log('journey_departure.vehicle_changed');

            return $departure->refresh();
        });
    }

    /**
     * Records what was actually paid, after the day.
     *
     * Never seeded from the estimate. A blank line stays blank, because the
     * difference between "nobody has entered this yet" and "this cost
     * nothing" is the whole value of having the column.
     */
    public function recordActualCosts(
        Admin $admin,
        JourneyDeparture $departure,
        int|float|string|null $vehicleCost = null,
        int|float|string|null $guideCost = null,
        int|float|string|null $permitCost = null,
        int|float|string|null $mealCost = null,
        ?string $notes = null,
        int|float|string|null $extraCost = null,
        int|float|string|null $egpPerUsd = null,
    ): JourneyDeparture {
        $this->assertCanManage($admin, $departure, allowClosed: true);

        return DB::transaction(function () use ($admin, $departure, $vehicleCost, $guideCost, $permitCost, $mealCost, $notes, $extraCost, $egpPerUsd): JourneyDeparture {
            $departure->refreshForUpdate();
            $previousTotal = $departure->actualCostEgp();
            $previous = $departure->only([
                'actual_vehicle_cost_egp', 'actual_guide_cost_egp', 'actual_permit_cost_egp',
                'actual_meal_cost_egp', 'actual_extra_cost_egp', 'actual_cost_notes',
                'actual_egp_per_usd', 'actual_costs_recorded_at',
            ]);

            if ($departure->hasActualCosts() && $departure->actual_egp_per_usd === null) {
                throw new JourneyDepartureException(__('admin.journey_departures.actual_fx_reconciliation'));
            }

            $costs = [
                'actual_vehicle_cost_egp' => Egp::parse($vehicleCost),
                'actual_guide_cost_egp' => Egp::parse($guideCost),
                'actual_permit_cost_egp' => Egp::parse($permitCost),
                'actual_meal_cost_egp' => Egp::parse($mealCost),
                'actual_extra_cost_egp' => Egp::parse($extraCost),
            ];
            $hasCosts = count(array_filter($costs, fn (?string $cost): bool => $cost !== null)) > 0;
            $rate = $departure->actual_egp_per_usd ?? ($hasCosts ? Egp::parseRate($egpPerUsd) : null);
            if (($hasCosts && $rate === null) || ($rate !== null
                && (bccomp($rate, '0', Egp::RATE_SCALE) <= 0 || bccomp($rate, '99999999.9999', Egp::RATE_SCALE) > 0))) {
                throw new JourneyDepartureException(__('admin.journey_departures.actual_fx_required'));
            }
            if ($departure->actual_egp_per_usd !== null && $egpPerUsd !== null
                && Egp::parseRate($egpPerUsd) !== $departure->actual_egp_per_usd) {
                throw new JourneyDepartureException(__('admin.journey_departures.actual_fx_immutable'));
            }

            $departure->forceFill([
                ...$costs,
                'actual_cost_notes' => $notes,
                'actual_egp_per_usd' => $rate,
                'actual_costs_recorded_at' => $departure->actual_costs_recorded_at ?? ($hasCosts ? now() : null),
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();

            activity('journeys')->performedOn($departure)->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'previous' => $previous,
                    'recorded' => $departure->only(array_keys($previous)),
                    'previous_actual_cost_egp' => $previousTotal,
                    'new_actual_cost_egp' => $departure->actualCostEgp(),
                ])->log('journey_departure.actual_costs_recorded');

            return $departure;
        });
    }

    /**
     * Moves the departure's own status. The bookings on it are left exactly
     * as they are: confirming that a van is arranged is not confirming a
     * price with eight customers, and cancelling a van is not cancelling
     * their holidays.
     */
    public function setStatus(Admin $admin, JourneyDeparture $departure, JourneyDepartureStatus $status, ?string $reason = null): JourneyDeparture
    {
        return DB::transaction(function () use ($admin, $departure, $status, $reason): JourneyDeparture {
            $departure->refreshForUpdate();
            $this->assertCanManage($admin, $departure, allowClosed: true);

            $previous = $departure->status;

            $departure->forceFill([
                'status' => $status->value,
                'updated_by_admin_id' => $admin->getKey(),
                // Cancelled departures retain their booking links until an
                // administrator explicitly reassigns each affected booking.
                ...($status === JourneyDepartureStatus::Cancelled
                    ? ['needs_review_at' => now(), 'review_reason' => $reason]
                    : []),
            ])->save();

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'previous_status' => $previous->value,
                    'new_status' => $status->value,
                    'reason' => $reason,
                    'passenger_count' => $departure->passengerCount(),
                ])
                ->log('journey_departure.status_changed');

            return $departure->refresh();
        });
    }

    /**
     * Clears the "needs review" flag once a person has looked.
     *
     * Only a person clears it. Nothing in the application clears it as a
     * side effect of something else, because the flag's only job is to say
     * that a human decision is outstanding.
     */
    public function clearReviewFlag(Admin $admin, JourneyDeparture $departure): JourneyDeparture
    {
        $this->assertCanManage($admin, $departure, allowClosed: true);

        $reason = $departure->review_reason;

        $departure->forceFill([
            'needs_review_at' => null,
            'review_reason' => null,
            'updated_by_admin_id' => $admin->getKey(),
        ])->save();

        activity('journeys')
            ->performedOn($departure)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $departure->reference,
                'cleared_reason' => $reason,
            ])
            ->log('journey_departure.review_cleared');

        return $departure->refresh();
    }

    private function assertCanManage(Admin $admin, JourneyDeparture $departure, bool $allowClosed = false): void
    {
        if (! $admin->can('update', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        if (! $allowClosed && ! $departure->status->acceptsAssignmentChanges()) {
            throw JourneyDepartureException::departureClosed();
        }
    }
}
