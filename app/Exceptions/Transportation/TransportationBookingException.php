<?php

namespace App\Exceptions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use DomainException;

/**
 * A transportation booking was asked to do something its own rules forbid.
 *
 * Thrown by the domain actions, never by a Filament component: the actions
 * are the authority on the lifecycle, so the same refusal reaches whichever
 * caller asked — a dashboard action today, a console command or a queued job
 * later. The message is translated because it is shown to an administrator.
 */
class TransportationBookingException extends DomainException
{
    public static function invalidTransition(
        TransportationBookingStatus $from,
        TransportationBookingStatus $to,
    ): self {
        return new self(__('admin.transportation.error_invalid_transition', [
            'from' => $from->label(),
            'to' => $to->label(),
        ]));
    }

    public static function priceRequired(): self
    {
        return new self(__('admin.transportation.error_price_required'));
    }

    public static function driverRequired(): self
    {
        return new self(__('admin.transportation.error_driver_required'));
    }

    public static function driverNotAssignable(string $driverName): self
    {
        return new self(__('admin.transportation.error_driver_inactive', ['driver' => $driverName]));
    }

    public static function bookingFinalised(): self
    {
        return new self(__('admin.transportation.error_booking_finalised'));
    }

    public static function returnDetailsRequired(): self
    {
        return new self(__('admin.transportation.error_return_details_required'));
    }

    public static function returnBeforePickup(): self
    {
        return new self(__('admin.transportation.error_return_before_pickup'));
    }
}
