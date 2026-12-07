<?php

namespace App\Services\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Models\JourneyDeparture;
use App\Support\Pricing\Egp;

/**
 * Whether a departure is actually ready to go out, asked BEFORE it runs.
 *
 * The previous model only ever answered this at completion: an operation
 * with no driver, no agreed fee or an unconfirmed booking on board looked
 * perfectly fine until somebody tried to close it, at which point the
 * refusal arrived hours after the van should have left. Readiness is a
 * planning question and belongs to planning.
 *
 * No new status
 * -------------
 * Readiness is DERIVED, every time it is asked, from the records that
 * already say these things. A "ready" status would be a fourth copy of
 * facts kept in three places, and it would be stale the moment a booking
 * was added or cancelled.
 *
 * Not the financial report
 * ------------------------
 * This is deliberately NOT the expense reconciliation. An expense nobody can
 * know yet — the permits bought on the morning, the lunch nobody has paid
 * for — must not hold up preparing a departure, and it stays unresolved in
 * the reconciliation until somebody finds out. What is here is only what
 * must be true for the operation to physically run: somebody to drive it, a
 * vehicle that seats the party, a guide where the journey includes one, and
 * agreements with each of them so nobody is sent out on an unrecorded
 * promise.
 */
class JourneyDepartureReadiness
{
    /**
     * What stands between this departure and running, in words.
     *
     * An empty list means ready. Everything in it is actionable by the
     * person reading it, which is the only reason to show it.
     *
     * @return list<string>
     */
    public function gaps(JourneyDeparture $departure): array
    {
        $departure->loadMissing(['journey', 'bookings', 'bookings.children']);

        $gaps = [];
        $bookings = $departure->eligibleBookings();

        if ($bookings->isEmpty()) {
            $gaps[] = __('admin.journey_departures.readiness_needs_bookings');
        }

        foreach ($bookings as $booking) {
            if (! $booking->status->canTransitionTo(JourneyBookingStatus::Completed)) {
                $gaps[] = __('admin.journey_departures.readiness_needs_confirmed_bookings');

                break;
            }
        }

        $gaps = [...$gaps, ...$this->vehicleGaps($departure)];

        if ($departure->driver_id === null) {
            $gaps[] = __('admin.journey_departures.readiness_needs_driver');
        }

        // The agreement, not the payment. A driver who has not been paid yet
        // is a settled obligation waiting its turn; a driver nobody agreed a
        // figure with is an operation about to run on an unrecorded promise.
        if ($departure->agreed_transportation_fee_egp === null) {
            $gaps[] = __('admin.journey_departures.readiness_needs_transportation_fee');
        }

        if ($departure->requiresGuideService()) {
            if ($departure->tour_guide_id === null) {
                $gaps[] = __('admin.journey_departures.readiness_needs_guide');
            }

            if ($departure->agreed_guide_fee_egp === null) {
                $gaps[] = __('admin.journey_departures.readiness_needs_guide_fee');
            }
        }

        return array_values(array_unique($gaps));
    }

    public function isReady(JourneyDeparture $departure): bool
    {
        return $this->gaps($departure) === [];
    }

    /**
     * Whether readiness is still a live question for this departure.
     *
     * A completed or cancelled operation is not unready: it is over. Asking
     * of one would put permanent warnings on historical records.
     */
    public function applies(JourneyDeparture $departure): bool
    {
        return ! in_array($departure->status, [
            JourneyDepartureStatus::Completed,
            JourneyDepartureStatus::Cancelled,
        ], true);
    }

    /**
     * The vehicle side: one that seats the party, and a journey that prices
     * it.
     *
     * @return list<string>
     */
    private function vehicleGaps(JourneyDeparture $departure): array
    {
        $gaps = [];
        $vehicle = $departure->operationalVehicle();

        if ($vehicle === null) {
            // Null with people on board means the party has outgrown the
            // largest vehicle. With nobody on board the missing bookings
            // are already reported above.
            if ($departure->passengerCount() > 0) {
                $gaps[] = __('admin.journey_departures.readiness_needs_vehicle');
            }

            return $gaps;
        }

        if ($departure->isVehicleUndersized()) {
            $gaps[] = __('admin.journey_departures.readiness_vehicle_undersized');
        }

        // A journey with no cost for the vehicle going out cannot be
        // budgeted, so its departure has no expected profit to compare
        // anything with. A configuration gap, reported where it is
        // noticed rather than discovered at completion.
        if (Egp::parse($departure->journey->{$vehicle->costColumn()}) === null) {
            $gaps[] = __('admin.journey_departures.readiness_journey_not_costed');
        }

        return $gaps;
    }
}
