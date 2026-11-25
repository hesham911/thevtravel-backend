<?php

namespace App\Enums\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;

/**
 * The three vehicles the operation runs, and nothing more.
 *
 * Not a fleet module: there is no registration, no driver roster and no
 * availability here. A category answers two questions and no others — how
 * many travellers fit, and which of a journey's configured vehicle costs
 * applies. Capacities exclude the driver and come from
 * config('journeys.vehicles').
 *
 * One vehicle per departure. A party larger than the minibus holds is
 * refused rather than split across two vehicles, because a second vehicle is
 * a second guide, a second cost line and a second departure, none of which
 * this model carries.
 */
enum VehicleCategory: string
{
    case PrivateCar = 'private_car';
    case Microbus = 'microbus';
    case Minibus = 'minibus';

    public function label(): string
    {
        return __('admin.journey_pricing.vehicle_'.$this->value);
    }

    public function minCapacity(): int
    {
        return (int) config('journeys.vehicles.'.$this->value.'.min_capacity');
    }

    public function maxCapacity(): int
    {
        return (int) config('journeys.vehicles.'.$this->value.'.max_capacity');
    }

    public function seats(int $travelers): bool
    {
        return $travelers >= $this->minCapacity() && $travelers <= $this->maxCapacity();
    }

    /** The journey column holding this vehicle's cost for one departure. */
    public function costColumn(): string
    {
        return match ($this) {
            self::PrivateCar => 'private_vehicle_cost_egp',
            self::Microbus => 'microbus_cost_egp',
            self::Minibus => 'minibus_cost_egp',
        };
    }

    public function bookingType(): JourneyBookingType
    {
        return $this === self::PrivateCar ? JourneyBookingType::Private : JourneyBookingType::Group;
    }

    /**
     * The vehicle a shared departure of this many travellers needs: the
     * microbus while they fit in one, the minibus above it.
     */
    public static function forGroupSize(int $travelers): self
    {
        if ($travelers <= self::Microbus->maxCapacity()) {
            return self::Microbus;
        }

        if ($travelers <= self::Minibus->maxCapacity()) {
            return self::Minibus;
        }

        throw JourneyBookingException::noVehicleSeatsParty($travelers);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
