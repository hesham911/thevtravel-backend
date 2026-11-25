<?php

namespace App\Enums\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;

/**
 * What the customer bought: an exclusive vehicle, or a seat on a shared one.
 *
 * This is a commercial choice the customer makes, not a size bracket the
 * backend infers. The two differ in what the customer is promised — Private
 * is a vehicle nobody else joins, Group is explicit agreement to share
 * transportation with other bookings — so a party of five that asked for
 * Private is refused rather than quietly reclassified, and a party of two
 * that asked for Group is refused rather than quietly upgraded.
 *
 * The sizes come from config('journeys.party'), because they describe the
 * fleet the operation runs today rather than a rule of the domain.
 */
enum JourneyBookingType: string
{
    case Private = 'private';
    case Group = 'group';

    public function label(): string
    {
        return __('admin.journey_pricing.booking_type_'.$this->value);
    }

    public function color(): string
    {
        return $this === self::Private ? 'info' : 'success';
    }

    /** The smallest party this type may be sold to. */
    public function minTravelers(): int
    {
        return (int) match ($this) {
            self::Private => config('journeys.party.private_min'),
            self::Group => config('journeys.party.group_min'),
        };
    }

    /** The largest party this type may be sold to. */
    public function maxTravelers(): int
    {
        return (int) match ($this) {
            self::Private => config('journeys.party.private_max'),
            self::Group => config('journeys.party.group_max'),
        };
    }

    public function accepts(int $travelers): bool
    {
        return $travelers >= $this->minTravelers() && $travelers <= $this->maxTravelers();
    }

    /** Request storage uses unsigned tiny integers for the party counts. */
    public function maxRequestTravelers(): int
    {
        return $this === self::Private ? $this->maxTravelers() : 255;
    }

    public function acceptsRequest(int $travelers): bool
    {
        return $travelers >= $this->minTravelers() && $travelers <= $this->maxRequestTravelers();
    }

    /**
     * Refuses a party this type cannot be sold to. The message names both
     * bounds, because "4 to 16 travellers" is the only answer that tells a
     * customer what to do next.
     */
    public function assertAccepts(int $travelers): void
    {
        if (! $this->accepts($travelers)) {
            throw JourneyBookingException::partySizeOutOfRange($this, $travelers);
        }
    }

    /**
     * The vehicle a party of this size travels in. Group splits at the
     * microbus's capacity; Private is always the private car.
     */
    public function vehicleFor(int $travelers): VehicleCategory
    {
        $this->assertAccepts($travelers);

        return match ($this) {
            self::Private => VehicleCategory::PrivateCar,
            self::Group => VehicleCategory::forGroupSize($travelers),
        };
    }

    /**
     * The type a party of this size would be offered if they expressed no
     * preference — used for an indicative catalogue price and for a legacy
     * booking that predates the choice, never to overrule a stated one.
     */
    public static function defaultFor(int $travelers): self
    {
        return $travelers <= (int) config('journeys.party.private_max') ? self::Private : self::Group;
    }

    /** Every party size this type can be sold to, in order. */
    public function supportedSizes(): array
    {
        return range($this->minTravelers(), $this->maxTravelers());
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
