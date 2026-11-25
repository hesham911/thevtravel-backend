<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use Illuminate\Support\Facades\DB;

/**
 * Takes a booking off an operational departure.
 *
 * Reassignment is this action followed by an assignment, deliberately in two
 * steps. Moving a booking in one move would hide the thing an operator needs
 * to see: the departure it left may no longer fill a van, and that is a
 * decision about the remaining customers rather than a side effect of
 * helping this one.
 *
 * The customer's price, discounts and status are untouched, exactly as on
 * assignment. The only column written on the booking is
 * `journey_departure_id`, set back to null.
 *
 * The vehicle recorded on the departure is left as it is. A departure that
 * drops from nine to five still has a minibus booked, and un-booking it is
 * an operational act with a supplier, not something to infer from a head
 * count.
 */
class RemoveBookingFromDeparture
{
    public function __construct(private readonly JourneyDepartureCosting $costing) {}

    public function handle(Admin $admin, JourneyDeparture $departure, JourneyBooking $booking): JourneyDeparture
    {
        if (! $admin->can('assign', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        return DB::transaction(function () use ($admin, $departure, $booking): JourneyDeparture {
            $booking->refreshForUpdate();
            $departure->refreshForUpdate();

            if ($booking->journey_departure_id !== $departure->getKey()) {
                throw JourneyDepartureException::notOnThisDeparture($booking);
            }

            if (! $departure->status->acceptsAssignmentChanges()) {
                throw JourneyDepartureException::departureClosed();
            }

            $before = $this->costing->for($departure);

            $booking->forceFill(['journey_departure_id' => null])->save();
            $departure->forceFill(['updated_by_admin_id' => $admin->getKey()])->save();

            $departure->refresh()->load(['journey', 'bookings']);
            $after = $this->costing->for($departure);

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'booking_reference' => $booking->reference,
                    'booking_id' => $booking->getKey(),
                    'travellers_removed' => $booking->total_travellers,
                    'passengers_before' => $before->passengerCount,
                    'passengers_after' => $after->passengerCount,
                    'estimated_profit_before' => $before->estimatedProfitUsd(),
                    'estimated_profit_after' => $after->estimatedProfitUsd(),
                    'vehicle_recorded' => $departure->vehicle_category?->value,
                    'vehicle_now_required' => $after->vehicle?->value,
                ])
                ->log('journey_departure.booking_removed');

            return $departure;
        });
    }
}
