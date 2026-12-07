<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\JourneyDeparture;
use App\Support\Pricing\Egp;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records that the company paid the tour guide the agreed lump sum for a
 * departure.
 *
 * Made by hand by an administrator who knows the transfer happened. It is
 * never a consequence of confirming a departure or a booking: confirmation
 * is a promise, payment is money leaving the account, and tying the two
 * together records payments that never happened.
 *
 * One payment per departure, in full, and therefore one payment however many
 * bookings travelled — the obligation it discharges is the departure's. The
 * row the payment is written to already exists, so idempotency is enforced
 * by a locked read inside the transaction rather than by a unique index: two
 * administrators pressing the button at once must not both record a payment.
 *
 * The amount must equal the agreed fee, in EGP. A part payment is not
 * something the operation does, so a different figure is a mistake rather
 * than an instalment, and it is reported as such instead of being stored.
 *
 * Payable after the operation has completed, deliberately. The guide is
 * often settled days later, and requiring the departure to be reopened to
 * record it would mean reopening a completed financial record to perform an
 * ordinary act. Only cancellation closes this off.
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
    public function handle(JourneyDeparture $departure, Admin $admin, array $data = []): JourneyDeparture
    {
        if (! $admin->can('payTourGuide', $departure)) {
            throw JourneyFinanceException::unauthorized();
        }

        return DB::transaction(function () use ($departure, $admin, $data): JourneyDeparture {
            $departure->refreshForUpdate();

            if ($departure->status === JourneyDepartureStatus::Cancelled) {
                throw JourneyFinanceException::guidePaymentOnCancelledDeparture();
            }

            if ($departure->tour_guide_id === null) {
                throw JourneyFinanceException::guidePaymentNeedsGuide();
            }

            $expected = Egp::parse($departure->agreed_guide_fee_egp);

            if ($expected === null) {
                throw JourneyFinanceException::guidePaymentNeedsAgreedFee();
            }

            // Optional in the payload precisely because it can only be the
            // agreed fee: a caller that omits it pays the fee, and one that
            // sends something else is told what it should have been rather
            // than having the figure silently corrected.
            $amount = Egp::parse($data['amount'] ?? null) ?? $expected;

            if (bccomp($amount, $expected, Egp::SCALE) !== 0) {
                throw JourneyFinanceException::guidePaymentAmountMismatch(
                    Egp::formatWithCurrency($expected),
                    Egp::formatWithCurrency($amount),
                );
            }

            $paidAt = filled($data['paid_at'] ?? null)
                ? Carbon::parse($data['paid_at'])->setTimezone(config('app.timezone'))
                : now();

            if ($departure->tour_guide_paid_at !== null) {
                throw JourneyFinanceException::guideAlreadyPaid();
            }

            $departure->forceFill([
                'tour_guide_paid_egp' => $amount,
                'tour_guide_paid_at' => $paidAt,
                'tour_guide_payment_reference' => $data['reference'] ?? null,
                'tour_guide_payment_notes' => $data['notes'] ?? null,
                'tour_guide_paid_by_admin_id' => $admin->getKey(),
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();

            $departure->refresh();

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'tour_guide_id' => $departure->tour_guide_id,
                    'amount_egp' => $amount,
                    'currency' => Egp::CURRENCY,
                    'paid_at' => $paidAt->toDateTimeString(),
                    'payment_reference' => $departure->tour_guide_payment_reference,
                ])
                ->log('journey_guide_payment.recorded');

            return $departure;
        });
    }
}
