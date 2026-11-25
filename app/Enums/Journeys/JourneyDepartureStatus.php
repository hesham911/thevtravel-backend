<?php

namespace App\Enums\Journeys;

/**
 * Where an operational departure stands.
 *
 * Deliberately not the customer's booking status. A departure being
 * confirmed says the vehicle and guide are arranged; it says nothing about
 * whether each booking on it has been confirmed with its customer, and
 * confirming a departure never moves a booking's own status.
 */
enum JourneyDepartureStatus: string
{
    case Planned = 'planned';
    case Confirmed = 'confirmed';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return __('admin.journey_departures.status_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Planned => 'warning',
            self::Confirmed => 'success',
            self::Completed => 'gray',
            self::Cancelled => 'danger',
        };
    }

    /**
     * Whether a departure in this state still holds its bookings. A
     * cancelled departure does not, which is what stops a booking that was
     * on one from counting as already assigned.
     */
    public function isActive(): bool
    {
        return $this !== self::Cancelled;
    }

    /** Whether bookings may still be added or removed. */
    public function acceptsAssignmentChanges(): bool
    {
        return $this === self::Planned || $this === self::Confirmed;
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
