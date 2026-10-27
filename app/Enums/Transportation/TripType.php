<?php

namespace App\Enums\Transportation;

/**
 * Whether the car is needed one way or there and back.
 *
 * A return trip is what makes the return date/time and the waiting fields
 * meaningful; a one-way trip must not carry them at all, which the public
 * request and the booking model both enforce rather than silently ignoring.
 */
enum TripType: string
{
    case OneWay = 'one_way';
    case Return = 'return';

    public function label(): string
    {
        return __('admin.transportation.trip_type_'.$this->value);
    }

    public function isReturn(): bool
    {
        return $this === self::Return;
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
