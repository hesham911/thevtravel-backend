<?php

namespace App\Exceptions\Journeys;

use App\Models\JourneyBooking;
use DomainException;

/**
 * An operational departure's rules refused an assignment.
 *
 * Kept apart from JourneyBookingException because these refusals are about
 * logistics rather than about a customer's booking: a van that will not hold
 * nine people is a different kind of problem from a price that cannot be
 * agreed, and an operations screen should be able to tell them apart.
 *
 * Thrown by the actions in App\Actions\Journeys, never by a Filament
 * component, so the same refusal reaches whichever caller asked. Messages
 * are translated because an administrator reads them.
 */
class JourneyDepartureException extends DomainException
{
    public static function unauthorized(): self
    {
        return new self(__('admin.journey_departures.error_unauthorized'));
    }

    /** A departure carries one journey; merging across journeys is not a merge. */
    public static function differentJourney(): self
    {
        return new self(__('admin.journey_departures.error_different_journey'));
    }

    /** One van leaves on one morning. */
    public static function differentDate(): self
    {
        return new self(__('admin.journey_departures.error_different_date'));
    }

    /**
     * Only Group bookings share a departure. A Private booking was sold an
     * exclusive vehicle, and putting another customer in it would break the
     * thing the customer paid extra for.
     */
    public static function notAGroupBooking(JourneyBooking $booking): self
    {
        return new self(__('admin.journey_departures.error_not_group', [
            'reference' => $booking->reference,
        ]));
    }

    /**
     * The booking is on another departure already. It is reassigned by
     * removing it first, explicitly — never moved silently, because the
     * departure it leaves may no longer be viable without it.
     */
    public static function alreadyAssigned(JourneyBooking $booking): self
    {
        return new self(__('admin.journey_departures.error_already_assigned', [
            'reference' => $booking->reference,
        ]));
    }

    public static function notOnThisDeparture(JourneyBooking $booking): self
    {
        return new self(__('admin.journey_departures.error_not_on_departure', [
            'reference' => $booking->reference,
        ]));
    }

    /** Beyond the largest vehicle the operation runs. */
    public static function capacityExceeded(int $combined, int $capacity): self
    {
        return new self(__('admin.journey_departures.error_capacity_exceeded', [
            'combined' => $combined,
            'capacity' => $capacity,
        ]));
    }

    /**
     * A cancelled or completed booking is not operational material. It is
     * neither assigned nor counted: the van is sized for the people who are
     * actually coming.
     */
    public static function bookingNotEligible(JourneyBooking $booking): self
    {
        return new self(__('admin.journey_departures.error_booking_not_eligible', [
            'reference' => $booking->reference,
        ]));
    }

    /** A cancelled or completed departure is a historical record. */
    public static function departureClosed(): self
    {
        return new self(__('admin.journey_departures.error_departure_closed'));
    }

    /** The vehicle an administrator picked will not hold the party on board. */
    public static function vehicleTooSmall(int $travelers, int $capacity): self
    {
        return new self(__('admin.journey_departures.error_vehicle_too_small', [
            'travelers' => $travelers,
            'capacity' => $capacity,
        ]));
    }

    /** A Group departure cannot run a private car. */
    public static function vehicleNotForGroups(): self
    {
        return new self(__('admin.journey_departures.error_vehicle_not_for_groups'));
    }

    public static function dateInPast(): self
    {
        return new self(__('admin.journey_departures.error_date_in_past'));
    }
}
