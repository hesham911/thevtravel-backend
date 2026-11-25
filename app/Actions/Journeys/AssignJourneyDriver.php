<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\DriverCompensationType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\DB;

/**
 * Puts a driver on a journey and records what they were promised for it.
 *
 * Journey driving is negotiated per booking. The transportation module's
 * global commission percentage is deliberately not offered as a default and
 * is never substituted: a driver who agreed a flat fee for a long desert
 * day has not agreed to a percentage of it, and silently applying one would
 * invent an agreement.
 *
 * Two shapes are supported, and exactly one of them is stored:
 *
 *   Fixed       a flat amount for the journey.
 *   Percentage  a share of the FINAL confirmed customer price — the price
 *               actually agreed, never the original quote, so a negotiated
 *               discount is shared as it would be in the conversation.
 *
 * The earning itself is not computed here. It is frozen at completion (see
 * CompleteJourneyBooking), which is the moment the driver has actually
 * earned it, and the driver ledger reads that frozen figure and nothing
 * else — so a later change to the agreement cannot rewrite what was earned
 * on a journey that has already run.
 */
class AssignJourneyDriver
{
    /**
     * @param  array{compensation_type?: string|DriverCompensationType|null, amount?: numeric-string|float|int|null, percentage?: numeric-string|float|int|null}  $agreement
     */
    public function handle(JourneyBooking $booking, Admin $admin, Driver $driver, array $agreement = []): JourneyBooking
    {
        if (! $admin->can('assignDriver', $booking)) {
            throw JourneyBookingException::unauthorized();
        }

        return DB::transaction(function () use ($booking, $admin, $driver, $agreement): JourneyBooking {
            $booking->refreshForUpdate();

            if ($booking->status->isFinal()) {
                throw JourneyBookingException::bookingIsFinal();
            }

            if (! $driver->isAssignable()) {
                throw JourneyBookingException::driverNotAssignable();
            }

            if ($booking->driver_compensation_earned_amount !== null) {
                throw JourneyFinanceException::compensationLockedByCompletion();
            }

            [$type, $amount, $percentage] = $this->readAgreement($agreement, $booking);

            $previousDriverId = $booking->driver_id;

            $booking->forceFill([
                'driver_id' => $driver->getKey(),
                'driver_compensation_type' => $type,
                // Only the column belonging to the agreed shape is kept, so
                // a booking can never carry a stale percentage beside a flat
                // amount and leave a reader guessing which one applies.
                'driver_compensation_amount' => $type === DriverCompensationType::Fixed ? $amount : null,
                'driver_compensation_percentage' => $type === DriverCompensationType::Percentage ? $percentage : null,
            ])->save();

            activity('journeys')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'driver_id' => $driver->getKey(),
                    'previous_driver_id' => $previousDriverId,
                    'compensation_type' => $type->value,
                    'amount' => $amount,
                    'percentage' => $percentage,
                    'currency' => $booking->currency,
                ])
                ->log('journey_booking.driver_assigned');

            return $booking->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $agreement
     * @return array{0: DriverCompensationType, 1: string|null, 2: string|null}
     */
    private function readAgreement(array $agreement, JourneyBooking $booking): array
    {
        $rawType = $agreement['compensation_type'] ?? $booking->driver_compensation_type;

        if ($rawType === null) {
            throw JourneyFinanceException::compensationNeedsAmount();
        }

        $type = $rawType instanceof DriverCompensationType ? $rawType : DriverCompensationType::from((string) $rawType);

        if ($type === DriverCompensationType::Fixed) {
            $amount = Money::parse($agreement['amount'] ?? $booking->driver_compensation_amount);

            if ($amount === null || Money::isNegative($amount)) {
                throw JourneyFinanceException::compensationNeedsAmount();
            }

            return [$type, $amount, null];
        }

        $percentage = Money::parse($agreement['percentage'] ?? $booking->driver_compensation_percentage);

        if ($percentage === null) {
            throw JourneyFinanceException::compensationNeedsAmount();
        }

        if (Money::isNegative($percentage) || Money::greaterThan($percentage, '100')) {
            throw JourneyFinanceException::compensationPercentageOutOfRange();
        }

        return [$type, null, $percentage];
    }
}
