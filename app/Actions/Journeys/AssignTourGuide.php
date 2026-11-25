<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\TourGuide;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\DB;

/**
 * Puts a tour guide on a journey and records what the company agreed to pay
 * them for it.
 *
 * The guide and the fee are agreed in the same conversation, so they are
 * set in the same operation: a guide on a booking with no agreed fee is an
 * obligation nobody can see, which is exactly what the financials section
 * is meant to prevent.
 *
 * The fee is a lump sum covering everything the guide arranges — tickets,
 * restaurants, the day itself. The company does not itemise it, so there is
 * one number here and no expense ledger anywhere.
 *
 * Once the guide has been paid, neither the guide nor the fee may be
 * changed by this action: the payment record would then describe an
 * agreement that no longer exists. Correcting a payment is its own
 * deliberate operation.
 */
class AssignTourGuide
{
    /**
     * @param  array{fee_amount?: numeric-string|float|int|null, agreement_notes?: string|null}  $agreement
     */
    public function handle(JourneyBooking $booking, Admin $admin, TourGuide $guide, array $agreement = []): JourneyBooking
    {
        if (! $admin->can('assignTourGuide', $booking)) {
            throw JourneyBookingException::unauthorized();
        }

        return DB::transaction(function () use ($booking, $admin, $guide, $agreement): JourneyBooking {
            $booking->refreshForUpdate();

            if ($booking->status->isFinal()) {
                throw JourneyBookingException::bookingIsFinal();
            }

            if (! $guide->isAssignable()) {
                throw JourneyBookingException::tourGuideNotAssignable();
            }

            if ($booking->isTourGuidePaid()) {
                throw JourneyFinanceException::guideFeeLockedByPayment();
            }

            $fee = Money::parse($agreement['fee_amount'] ?? $booking->tour_guide_fee_amount);

            if ($fee === null || Money::isNegative($fee)) {
                throw JourneyFinanceException::guidePaymentNeedsAgreedFee();
            }

            $previousGuideId = $booking->tour_guide_id;

            $booking->forceFill([
                'tour_guide_id' => $guide->getKey(),
                'tour_guide_fee_amount' => $fee,
                'tour_guide_agreement_notes' => $agreement['agreement_notes'] ?? $booking->tour_guide_agreement_notes,
            ])->save();

            activity('journeys')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'tour_guide_id' => $guide->getKey(),
                    'previous_tour_guide_id' => $previousGuideId,
                    'fee_amount' => $fee,
                    'currency' => $booking->currency,
                ])
                ->log('journey_booking.tour_guide_assigned');

            return $booking->refresh();
        });
    }
}
