<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyDeparture;
use Illuminate\Support\Facades\DB;

/**
 * The operational edits an administrator makes to a departure: which vehicle
 * is really going out, and where the departure stands.
 *
 * Grouped into one action because they share one invariant — none of them
 * may touch a customer. Changing a vehicle or cancelling the departure
 * writes nothing to any booking: no price, no discount, no status. A
 * customer is repriced only through the booking's own recorded override
 * action, by somebody who decided to and said why.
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
                // A private car is right for a private customer's own van and
                // wrong for a shared one — the refusal is about sharing, not
                // about the car.
                if ($vehicle === VehicleCategory::PrivateCar && ! $departure->isExclusivePrivate()) {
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

    // Recording what the operation really cost is no longer here.
    //
    // It used to be four fixed columns — vehicle, permits, meals and a
    // bucket called "extra" — written in one call. A journey's budget is
    // whatever expense items the owner defined, so a journey with five real
    // expenses could name two of them and had to pile the rest into
    // "extra"; the actual cost could then never be compared with the budget
    // it existed to test. The vehicle column was worse than incomplete: the
    // vehicle and the driver are ONE agreed EGP fee, so a second place to
    // record the van let the same money be subtracted twice.
    //
    // Expenses are now itemised rows, recorded one at a time by
    // RecordDepartureExpense, which also fixes the rate this operation
    // reports at. See that action for why "unknown" is kept distinct from
    // zero.

    /**
     * Moves the departure's own status. The bookings on it are left exactly
     * as they are: confirming that a van is arranged is not confirming a
     * price with eight customers, and cancelling a van is not cancelling
     * their holidays.
     */
    public function setStatus(Admin $admin, JourneyDeparture $departure, JourneyDepartureStatus $status, ?string $reason = null): JourneyDeparture
    {
        // Completion is not a status change. It freezes who drove and what
        // they earned, which is what the driver settlement is later built
        // from, so it has one entry point and this is not it. Allowing it
        // here would let a departure be marked as performed with no earning
        // recorded against anybody — a day's work the driver is never paid
        // for, and nothing in the system to say so.
        if ($status === JourneyDepartureStatus::Completed) {
            throw JourneyDepartureException::completionNeedsItsOwnAction();
        }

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
