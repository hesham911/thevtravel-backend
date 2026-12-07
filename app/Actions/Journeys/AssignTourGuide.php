<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Support\Pricing\Egp;
use Illuminate\Support\Facades\DB;

/**
 * Puts a tour guide on a departure and records the EGP lump sum agreed for
 * it.
 *
 * In pounds, because that is the currency the guide is paid in. A guide
 * costing 2,400 EGP on one operation and 1,500 EGP on another depends on the
 * day and the language, and the figure stored is the agreement itself rather
 * than a dollar conversion of it that a later rate change would rewrite.
 *
 * One departure, one guide, one obligation. A guide who takes three merged
 * bookings around Luxor for a day is owed one fee for that day, not one per
 * party, and this is where that fact is kept so it cannot be counted twice.
 *
 * The guide and the fee are agreed in the same conversation, so they are set
 * in the same operation: a guide on a departure with no agreed fee is an
 * obligation nobody can see, which is exactly what this section exists to
 * prevent.
 *
 * The fee is a lump sum covering everything the guide arranges — tickets,
 * restaurants, the day itself. The company does not itemise it, so there is
 * one number here and no expense ledger anywhere. It is not derived from the
 * journey's estimated guide cost, which is a pricing input, nor changed by a
 * discount given to a customer.
 *
 * Once the guide has been paid, neither the guide nor the fee may be changed
 * by this action: the payment record would then describe an agreement that no
 * longer exists. Correcting a payment is its own deliberate operation.
 */
class AssignTourGuide
{
    /**
     * @param  array{fee_amount?: numeric-string|float|int|null, agreement_notes?: string|null}  $agreement
     */
    public function handle(JourneyDeparture $departure, Admin $admin, TourGuide $guide, array $agreement = []): JourneyDeparture
    {
        if (! $admin->can('assignTourGuide', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        return DB::transaction(function () use ($departure, $admin, $guide, $agreement): JourneyDeparture {
            $departure->refreshForUpdate();

            if (! $departure->status->acceptsAssignmentChanges()) {
                throw JourneyDepartureException::departureClosed();
            }

            if (! $guide->isAssignable()) {
                throw JourneyDepartureException::tourGuideNotAssignable();
            }

            // A guide is not a fact about every journey. Assigning one to a
            // departure whose journey has no guide service would create an
            // obligation the business does not owe, and would then hold the
            // operation's financial report open waiting for it to be
            // settled.
            if (! $departure->requiresGuideService()) {
                throw JourneyDepartureException::guideServiceNotApplicable();
            }

            if ($departure->isTourGuidePaid()) {
                throw JourneyFinanceException::guideFeeLockedByPayment();
            }

            $fee = Egp::parse($agreement['fee_amount'] ?? $departure->agreed_guide_fee_egp);

            if ($fee === null) {
                throw JourneyFinanceException::guidePaymentNeedsAgreedFee();
            }

            $previousGuideId = $departure->tour_guide_id;

            $departure->forceFill([
                'tour_guide_id' => $guide->getKey(),
                'agreed_guide_fee_egp' => $fee,
                'tour_guide_agreement_notes' => $agreement['agreement_notes'] ?? $departure->tour_guide_agreement_notes,
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'tour_guide_id' => $guide->getKey(),
                    'previous_tour_guide_id' => $previousGuideId,
                    'guide_fee_egp' => $fee,
                    'currency' => Egp::CURRENCY,
                    'bookings_covered' => $departure->eligibleBookings()->count(),
                ])
                ->log('journey_departure.tour_guide_assigned');

            return $departure->refresh();
        });
    }
}
