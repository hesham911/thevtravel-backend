<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records that the company paid the tour guide the agreed lump sum.
 *
 * Made by hand by an administrator who knows the transfer happened. It is
 * never a consequence of confirming a booking: confirmation is a promise,
 * payment is money leaving the account, and tying the two together records
 * payments that never happened.
 *
 * One payment per booking, in full, before the journey. The row the payment
 * is written to already exists — it is the booking — so idempotency is
 * enforced by a locked read inside the transaction rather than by a unique
 * index: two administrators pressing the button at once must not both
 * record a payment.
 *
 * The amount must equal the agreed fee. A part payment is not something the
 * operation does, so a different figure is a mistake rather than an
 * instalment, and it is reported as such instead of being stored.
 *
 * The agreed fee and the payment are two separate records, not one expense
 * counted twice: the fee is what the company owes from the moment the guide
 * is assigned, and this is the moment it stopped owing it.
 */
class RecordTourGuidePayment
{
    /**
     * @param  array{amount?: numeric-string|float|int|null, paid_at?: string|CarbonInterface|null, reference?: string|null, notes?: string|null}  $data
     */
    public function handle(JourneyBooking $booking, Admin $admin, array $data = []): JourneyBooking
    {
        if (! $admin->can('payTourGuide', $booking)) {
            throw JourneyFinanceException::unauthorized();
        }

        return DB::transaction(function () use ($booking, $admin, $data): JourneyBooking {
            $booking->refreshForUpdate();

            if ($booking->status === JourneyBookingStatus::Cancelled) {
                throw JourneyFinanceException::guidePaymentOnCancelledBooking();
            }

            if ($booking->tour_guide_id === null) {
                throw JourneyFinanceException::guidePaymentNeedsGuide();
            }

            $expected = Money::parse($booking->tour_guide_fee_amount);

            if ($expected === null) {
                throw JourneyFinanceException::guidePaymentNeedsAgreedFee();
            }

            // Optional in the payload precisely because it can only be the
            // agreed fee: a caller that omits it pays the fee, and one that
            // sends something else is told what it should have been rather than
            // having the figure silently corrected.
            $amount = Money::parse($data['amount'] ?? null) ?? $expected;

            if (Money::compare($amount, $expected) !== 0) {
                throw JourneyFinanceException::guidePaymentAmountMismatch(
                    Money::formatWithCurrency($expected),
                    Money::formatWithCurrency($amount),
                );
            }

            $paidAt = filled($data['paid_at'] ?? null)
                ? Carbon::parse($data['paid_at'])->setTimezone(config('app.timezone'))
                : now();

            if ($booking->tour_guide_paid_at !== null) {
                throw JourneyFinanceException::guideAlreadyPaid();
            }

            $booking->forceFill([
                'tour_guide_paid_amount' => $amount,
                'tour_guide_paid_at' => $paidAt,
                'tour_guide_payment_reference' => $data['reference'] ?? null,
                'tour_guide_payment_notes' => $data['notes'] ?? null,
                'tour_guide_paid_by_admin_id' => $admin->getKey(),
            ])->save();

            $booking->refresh();

            activity('journeys')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'tour_guide_id' => $booking->tour_guide_id,
                    'amount' => $amount,
                    'currency' => $booking->currency,
                    'paid_at' => $paidAt->toDateTimeString(),
                    'payment_reference' => $booking->tour_guide_payment_reference,
                ])
                ->log('journey_guide_payment.recorded');

            return $booking;
        });
    }
}
