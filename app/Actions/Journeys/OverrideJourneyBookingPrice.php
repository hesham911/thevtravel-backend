<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\DB;

/**
 * Agrees a final price different from the one the backend calculated.
 *
 * Journeys are negotiated, so this is an ordinary part of the work rather
 * than an exception — but it is money, so it leaves a full record: the
 * original quote is untouched, the agreed figure is stored beside it, and
 * the reason, the administrator and the moment are all kept. The difference
 * between the two is derived from them and is never a third editable
 * number.
 *
 * A reason is required, and not as a formality: the figure on a confirmed
 * booking is what the company will collect in cash, and six months later
 * "why is this one 400 less" has to have an answer.
 *
 * Only before confirmation. Once a booking is confirmed the price is what
 * both sides agreed and the collection will be checked against it; changing
 * it afterwards would move the figure the driver is accountable for. A
 * genuine later change is a cancellation and a new booking, which keeps the
 * financial history of the first one intact.
 */
class OverrideJourneyBookingPrice
{
    public function handle(JourneyBooking $booking, Admin $admin, int|float|string $amount, string $reason): JourneyBooking
    {
        if (! $admin->can('agreePrice', $booking)) {
            throw JourneyBookingException::unauthorized();
        }

        return DB::transaction(function () use ($booking, $admin, $amount, $reason): JourneyBooking {
            $booking->refreshForUpdate();

            if (! $booking->status->allowsPriceNegotiation()) {
                throw JourneyBookingException::priceLocked();
            }

            $reason = trim($reason);

            if ($reason === '') {
                throw JourneyBookingException::priceOverrideNeedsReason();
            }

            $agreed = Money::parse($amount);

            if ($agreed === null || Money::isNegative($agreed)) {
                throw JourneyBookingException::confirmationNeedsPrice();
            }

            $booking->forceFill([
                'final_price_amount' => $agreed,
                'price_override_reason' => $reason,
                'price_overridden_by_admin_id' => $admin->getKey(),
                'price_overridden_at' => now(),
            ])->save();

            activity('journeys')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'original_price_amount' => $booking->original_price_amount,
                    'final_price_amount' => $agreed,
                    'difference' => Money::subtract($agreed, $booking->original_price_amount ?? Money::ZERO),
                    'currency' => $booking->currency,
                    'reason' => $reason,
                ])
                ->log('journey_booking.price_overridden');

            return $booking->refresh();
        });
    }
}
