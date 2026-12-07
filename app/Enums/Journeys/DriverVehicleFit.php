<?php

namespace App\Enums\Journeys;

/**
 * How a driver's own vehicle sits against the one a departure's party needs.
 *
 * Advisory, and only advisory. Nothing in the domain refuses an assignment on
 * the strength of this: substituting a larger vehicle when the small one is
 * unavailable is ordinary dispatch, and a rule that refused it would stop a
 * departure that can physically run. The four cases exist so the office can
 * see which situation it is in at the moment of choosing, instead of
 * discovering it on the morning.
 *
 * Derived from `passenger_capacity`, never from `car_type`
 * ------------------------------------------------------
 * `drivers.car_type` is free text an administrator types ("Microbus",
 * "microbus", "H1", "هايس"). Matching a category on that string would be a
 * guess dressed as a check. `passenger_capacity` is a validated integer, so
 * the driver's category is read from it through the same
 * `config('journeys.vehicles')` bands every other part of the domain uses.
 * The typed `car_type` is still shown to the reader in the option label; it
 * simply does not decide anything.
 */
enum DriverVehicleFit: string
{
    /** The driver's vehicle is the category this party needs. */
    case Matches = 'matches';

    /** A different, roomier category. Allowed, and not an error. */
    case LargerVehicle = 'larger_vehicle';

    /** The party does not fit in this driver's vehicle. */
    case InsufficientCapacity = 'insufficient_capacity';

    /** No usable capacity is recorded, so nothing can be compared. */
    case Unknown = 'unknown';

    /**
     * Whether this deserves a warning rather than a note.
     *
     * Only one of the four does. A larger vehicle must never be presented as
     * an operational error merely because its category differs.
     */
    public function isWarning(): bool
    {
        return $this === self::InsufficientCapacity;
    }
}
