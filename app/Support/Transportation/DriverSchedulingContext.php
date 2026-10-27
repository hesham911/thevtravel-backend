<?php

namespace App\Support\Transportation;

use App\Models\Driver;
use App\Models\TransportationBooking;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What the dispatcher needs to see about one driver before putting them on
 * one booking: what else that driver is doing around the same time, and
 * whether the car is big enough.
 *
 * Advisory by design. Nothing here blocks an assignment — a dispatcher who
 * knows two jobs are ten minutes apart in the same street may still want
 * both on one driver, and the system has no way to judge that. Only two
 * things actually prevent an assignment, and neither is a judgement call:
 * an inactive driver, and a booking that is already completed or cancelled
 * (see AssignDriverToBooking).
 *
 * The window deliberately covers the whole service, return leg and agreed
 * waiting time included, so a wait-and-return job shows the hours it really
 * occupies instead of a single pickup time.
 */
class DriverSchedulingContext
{
    /** How far either side of the service window counts as "nearby". */
    private const NEARBY_HOURS = 6;

    /**
     * The shortest time a trip is assumed to occupy a car when nothing says
     * otherwise. A one-way transfer stores a pickup time and no end, so
     * without a floor two jobs leaving at the same minute would not overlap
     * arithmetically — and that is precisely the clash a dispatcher most
     * needs pointed out. An hour is a guess, which is why the result is a
     * warning and never a refusal.
     */
    private const MINIMUM_SERVICE_MINUTES = 60;

    /**
     * @param  Collection<int, TransportationBooking>  $nearbyBookings
     * @param  Collection<int, TransportationBooking>  $overlappingBookings
     */
    private function __construct(
        public readonly Driver $driver,
        public readonly TransportationBooking $booking,
        public readonly Collection $nearbyBookings,
        public readonly Collection $overlappingBookings,
        public readonly bool $hasEnoughSeats,
        public readonly bool $hasEnoughLuggageSpace,
    ) {}

    public static function for(Driver $driver, TransportationBooking $booking): self
    {
        $windowStart = $booking->pickup_at->copy()->subHours(self::NEARBY_HOURS);
        $windowEnd = self::serviceWindowEnd($booking)->copy()->addHours(self::NEARBY_HOURS);

        $nearby = $driver->bookings()
            ->open()
            ->whereKeyNot($booking->getKey())
            ->whereBetween('pickup_at', [$windowStart, $windowEnd])
            ->orderBy('pickup_at')
            ->get();

        return new self(
            driver: $driver,
            booking: $booking,
            nearbyBookings: $nearby,
            overlappingBookings: $nearby->filter(
                fn (TransportationBooking $other): bool => self::overlaps($booking, $other),
            )->values(),
            hasEnoughSeats: $driver->canCarry($booking->total_passengers),
            hasEnoughLuggageSpace: self::hasLuggageSpace($driver, $booking),
        );
    }

    /** Whether anything about this pairing is worth warning the dispatcher about. */
    public function hasWarnings(): bool
    {
        return ! $this->hasEnoughSeats
            || ! $this->hasEnoughLuggageSpace
            || $this->overlappingBookings->isNotEmpty();
    }

    /**
     * The warnings as lines of translated text, ready to be shown next to
     * the driver select or attached to a notification.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $warnings = [];

        if (! $this->hasEnoughSeats) {
            $warnings[] = __('admin.transportation.warning_capacity', [
                'passengers' => $this->booking->total_passengers,
                'capacity' => $this->driver->passenger_capacity,
            ]);
        }

        if (! $this->hasEnoughLuggageSpace) {
            $warnings[] = __('admin.transportation.warning_luggage', [
                'luggage' => $this->booking->luggage_count,
                'capacity' => $this->driver->luggage_capacity,
            ]);
        }

        foreach ($this->overlappingBookings as $other) {
            $warnings[] = __('admin.transportation.warning_conflict', [
                'reference' => $other->reference,
                'pickup' => $other->pickup_at->format('Y-m-d H:i'),
            ]);
        }

        return $warnings;
    }

    /**
     * Two services clash when the time one occupies overlaps the other's —
     * pickup to return (or pickup plus agreed waiting) on both sides.
     */
    private static function overlaps(TransportationBooking $booking, TransportationBooking $other): bool
    {
        return $booking->pickup_at->lt(self::serviceWindowEnd($other))
            && $other->pickup_at->lt(self::serviceWindowEnd($booking));
    }

    /**
     * When the car is free again: the booking's own end — return leg or
     * agreed waiting included — but never less than the assumed minimum.
     */
    private static function serviceWindowEnd(TransportationBooking $booking): CarbonInterface
    {
        $end = $booking->serviceEndsAt();
        $floor = $booking->pickup_at->copy()->addMinutes(self::MINIMUM_SERVICE_MINUTES);

        return $end->greaterThan($floor) ? $end : $floor;
    }

    /**
     * Luggage is only checked when both numbers are known: luggage count is
     * optional on a booking and capacity is optional on a driver, and a
     * missing number is not a shortfall.
     */
    private static function hasLuggageSpace(Driver $driver, TransportationBooking $booking): bool
    {
        if ($booking->luggage_count === null || $driver->luggage_capacity === null) {
            return true;
        }

        return $booking->luggage_count <= $driver->luggage_capacity;
    }
}
