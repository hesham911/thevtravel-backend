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
 * Allowed after confirmation too, and this is deliberate. A price agreed in
 * December is renegotiated in March often enough to be ordinary: a child is
 * added, a party shrinks, a discount is agreed with a returning customer.
 * The only route the software used to offer was cancel-and-rebook, which
 * threw away the booking's history, its departure assignment and every
 * payment recorded against it in order to change one figure — so
 * administrators either did that or left the wrong price standing and
 * reconciled by hand.
 *
 * Two things bound it:
 *
 *   the booking must still be open   a completed or cancelled booking is a
 *                                    closed financial record. A performed
 *                                    journey's price is the figure the
 *                                    driver was accountable for.
 *
 *   never below what was collected   a lower figure than the customer has
 *                                    already paid would leave the booking
 *                                    owing them a refund that nothing here
 *                                    is going to pay. Refused, not recorded.
 *
 * The original quote is never touched by any of this, so the negotiation is
 * always legible: quote, agreed figure, reason, who, when.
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

            if (! $booking->status->allowsCommercialAdjustment()) {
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

            // The floor is what the customer has actually paid. Below it the
            // booking would be over-collected, which is a refund obligation
            // the business has no agreed process for and the software would
            // simply have gone quiet about.
            $collected = $booking->collectedAmount();

            if (Money::compare($agreed, $collected) < 0) {
                throw JourneyBookingException::priceBelowCollected(
                    Money::formatWithCurrency($collected),
                    Money::formatWithCurrency($agreed),
                );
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
                    // Said plainly in the trail: an adjustment to a confirmed
                    // booking is a different act from pre-confirmation
                    // negotiation, and a reader six months later should not
                    // have to infer which this was.
                    'status_when_agreed' => $booking->status->value,
                    'after_confirmation' => ! $booking->status->allowsPriceNegotiation(),
                    'collected_at_the_time' => $collected,
                ])
                ->log('journey_booking.price_overridden');

            return $booking->refresh();
        });
    }
}
