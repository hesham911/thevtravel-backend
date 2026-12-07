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
 * Records that the company paid the driver the agreed combined
 * transportation fee for a departure, in EGP.
 *
 * The driver's counterpart of the guide payment, and deliberately identical
 * in shape: one agreed obligation, one payment that discharges it, two
 * separate records. The obligation existed from the moment the fee was
 * agreed; this is the moment the company stopped owing it. A payment never
 * recognises the underlying expense a second time, which is why
 * profitability reads the agreed fee and not this figure.
 *
 * In pounds. The company owes the driver 8,500 EGP for the van and the day's
 * driving, and it settles that in pounds. This has nothing to do with the
 * dollars the same driver may be holding on the company's behalf from
 * customers: that is a separate obligation running the other way, in another
 * currency, with its own handover record. The two are never netted here —
 * subtracting one from the other would conflate two unrelated balances and
 * lose both.
 *
 * Made by hand by an administrator who knows the transfer happened. It is
 * never a consequence of completing a departure: completion says the work
 * was done and the fee was earned, not that it was paid.
 *
 * Payable after completion, deliberately. Drivers are commonly settled days
 * or weeks later, and requiring a completed operation to be reopened to
 * record an ordinary payment would mean reopening a closed financial record
 * as routine. Only cancellation closes this off.
 *
 * One payment in full. A part payment is not an arrangement the company
 * makes, so a different figure is a mistake rather than an instalment and is
 * reported as such. Idempotency is enforced by a locked read inside the
 * transaction, because the row being written already exists and no unique
 * index can stand in for it: two administrators pressing the button at once
 * must not both record a payment.
 */
class RecordTransportationFeePayment
{
    /**
     * @param  array{amount?: numeric-string|float|int|null, paid_at?: string|CarbonInterface|null, reference?: string|null, notes?: string|null}  $data
     */
    public function handle(JourneyDeparture $departure, Admin $admin, array $data = []): JourneyDeparture
    {
        if (! $admin->can('payDriver', $departure)) {
            throw JourneyFinanceException::unauthorized();
        }

        return DB::transaction(function () use ($departure, $admin, $data): JourneyDeparture {
            $departure->refreshForUpdate();

            if ($departure->status === JourneyDepartureStatus::Cancelled) {
                throw JourneyFinanceException::transportationPaymentOnCancelledDeparture();
            }

            if ($departure->driver_id === null && $departure->completed_driver_id === null) {
                throw JourneyFinanceException::transportationPaymentNeedsDriver();
            }

            $expected = Egp::parse($departure->agreed_transportation_fee_egp);

            if ($expected === null) {
                throw JourneyFinanceException::transportationPaymentNeedsAgreedFee();
            }

            if ($departure->transportation_fee_paid_at !== null) {
                throw JourneyFinanceException::transportationFeeAlreadyPaid();
            }

            // Optional in the payload precisely because it can only be the
            // agreed fee: a caller that omits it pays the fee, and one that
            // sends something else is told what it should have been rather
            // than having the figure silently corrected.
            $amount = Egp::parse($data['amount'] ?? null) ?? $expected;

            if (bccomp($amount, $expected, Egp::SCALE) !== 0) {
                throw JourneyFinanceException::transportationPaymentAmountMismatch(
                    Egp::formatWithCurrency($expected),
                    Egp::formatWithCurrency($amount),
                );
            }

            $paidAt = filled($data['paid_at'] ?? null)
                ? Carbon::parse($data['paid_at'])->setTimezone(config('app.timezone'))
                : now();

            $departure->forceFill([
                'transportation_fee_paid_egp' => $amount,
                'transportation_fee_paid_at' => $paidAt,
                'transportation_fee_payment_reference' => $data['reference'] ?? null,
                'transportation_fee_payment_notes' => $data['notes'] ?? null,
                'transportation_fee_paid_by_admin_id' => $admin->getKey(),
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();

            $departure->refresh();

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'driver_id' => $departure->completed_driver_id ?? $departure->driver_id,
                    'amount_egp' => $amount,
                    'currency' => Egp::CURRENCY,
                    'paid_at' => $paidAt->toDateTimeString(),
                    'payment_reference' => $departure->transportation_fee_payment_reference,
                    // Said plainly in the trail: this settles the company's
                    // EGP obligation and says nothing about the dollars the
                    // driver may be holding for it.
                    'settles' => 'journey_transportation_obligation',
                ])
                ->log('journey_transportation_payment.recorded');

            return $departure;
        });
    }
}
