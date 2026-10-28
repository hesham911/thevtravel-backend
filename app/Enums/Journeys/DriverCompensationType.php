<?php

namespace App\Enums\Journeys;

/**
 * How a driver's pay for one journey was agreed.
 *
 * Journey work is negotiated per booking, so the global transportation
 * commission percentage is deliberately NOT a default here: substituting it
 * silently would invent an agreement nobody made. An administrator records
 * what was agreed for this journey, either as a flat amount or as a share of
 * the final confirmed customer price.
 */
enum DriverCompensationType: string
{
    /** A flat amount for the journey, whatever the customer paid. */
    case Fixed = 'fixed';

    /** A share of the final confirmed journey price. */
    case Percentage = 'percentage';

    public function label(): string
    {
        return __('admin.journey_bookings.driver_compensation_'.$this->value);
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
