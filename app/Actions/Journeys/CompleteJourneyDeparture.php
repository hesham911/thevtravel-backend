<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Support\Journeys\JourneyBusinessDate;
use App\Support\Pricing\Egp;
use Illuminate\Support\Facades\DB;

/**
 * The one action that closes an operation: it completes the departure AND
 * the bookings that travelled on it, freezes what the driver earned, and
 * freezes the budget the result will be measured against — all in one
 * transaction.
 *
 * One action, because it is one event
 * -----------------------------------
 * The van went out on Tuesday morning carrying three bookings. That is a
 * single fact about the world, and it used to take four separate
 * administrative acts to record: complete each booking, then complete the
 * departure. Every one of those was a chance to stop halfway, and the
 * halfway states were ones the business does not have — a performed
 * departure whose customers are still merely confirmed, or completed
 * bookings on an operation nobody ever closed and no driver was ever owed
 * for. Making it one call removes the possibility rather than documenting
 * it.
 *
 * Which bookings are completed
 * ----------------------------
 * The ones travelling: every booking on the departure that is not cancelled.
 * A cancelled booking stays cancelled — its history is worth keeping and it
 * did not travel. There is no separate notion of a booking that was on the
 * van but did not receive the service, because the business has no agreed
 * treatment for one: an administrator who knows a party did not travel
 * removes them from the departure or cancels the booking, both of which are
 * deliberate recorded acts with their own rules. Inventing a silent
 * third state here would be inventing commercial policy.
 *
 * What is frozen, once, and never recomputed
 * ------------------------------------------
 *   completed_driver_id            who actually drove. Reassigning the
 *                                  departure afterwards cannot move the
 *                                  earning to somebody else.
 *   transportation_fee_earned_egp  the agreed combined fee as it stood at
 *                                  this moment. ONE earning, however many
 *                                  bookings were on board.
 *   reporting_egp_per_usd          the rate this operation's pounds are
 *                                  reported in dollars at, if nothing has
 *                                  fixed it yet — so a later rate change
 *                                  cannot rewrite the historical report.
 *   estimate_snapshot              the budget, itemised. Without it, editing
 *                                  a journey's costs or renaming an expense
 *                                  silently rewrote what every past
 *                                  operation was expected to cost, and the
 *                                  actual-versus-estimated variance moved
 *                                  whenever the configuration did.
 *   completed_at                   when the work was done, which is the
 *                                  month the settlement guard places the
 *                                  earning in.
 *
 * What completion is NOT
 * ----------------------
 * It is not a payment and not a collection. The driver has earned the fee
 * and has not been paid it; the guide is owed theirs; customers may still
 * owe money. None of that blocks completion, and nothing here settles any of
 * it — an operation that ran is an operational fact, and requiring the books
 * to balance first would mean refusing to record what actually happened. The
 * payment and collection actions all remain available afterwards, which is
 * the ordinary case rather than an exception.
 *
 * Idempotent and safe under concurrency: the departure row is locked for the
 * transaction and an already-completed departure is refused, so two
 * administrators pressing the button together produce one earning.
 */
class CompleteJourneyDeparture
{
    public function __construct(
        private readonly CompleteJourneyBooking $completeBooking,
        private readonly JourneyDepartureCosting $costing,
    ) {}

    public function handle(Admin $admin, JourneyDeparture $departure): JourneyDeparture
    {
        if (! $admin->can('complete', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        return DB::transaction(function () use ($admin, $departure): JourneyDeparture {
            $departure->refreshForUpdate();

            if ($departure->status === JourneyDepartureStatus::Completed) {
                throw JourneyDepartureException::alreadyCompleted();
            }

            if ($departure->status === JourneyDepartureStatus::Cancelled) {
                throw JourneyDepartureException::departureClosed();
            }

            // An operation cannot have run before it was scheduled to.
            // Completion is the one act that freezes the driver's earning,
            // the reporting rate and the budget, and completes every
            // customer's service — so recognising it for a departure still
            // in the future records revenue and a service nobody has
            // received yet, and does it in a form that is deliberately
            // immutable afterwards.
            //
            // Measured in whole days, because departure_date is a date: the
            // van that goes out this morning is completed this evening, and
            // refusing that would need a time of day the business does not
            // record. Tomorrow's departure is refused; today's is not.
            //
            // Server-side, in the action every caller goes through, rather
            // than on the button: hiding the action would leave the same
            // write reachable from a crafted request, and this is an
            // accounting guard rather than a hint.
            if ($departure->departure_date?->toDateString() > JourneyBusinessDate::today()->toDateString()) {
                throw JourneyDepartureException::completionBeforeDeparture($departure);
            }

            // An operation that ran had somebody driving it. Completing a
            // departure with no driver would leave an earning nobody is owed
            // and a cash liability attached to nobody.
            if ($departure->driver_id === null) {
                throw JourneyDepartureException::completionNeedsDriver();
            }

            if ($departure->agreed_transportation_fee_egp === null) {
                throw JourneyFinanceException::completionNeedsCompensation();
            }

            $departure->load(['journey', 'bookings', 'bookings.children']);
            $travelling = $departure->eligibleBookings();

            // A departure nobody travelled on did not run. Refusing it here
            // keeps an empty operation from posting a driver earning.
            if ($travelling->isEmpty()) {
                throw JourneyDepartureException::completionNeedsBookings();
            }

            // Every party on the van must have a confirmed commercial
            // agreement before the operation can be closed. Checked here,
            // for all of them, rather than discovered partway through the
            // loop below: a booking still pending has no agreed price, so
            // completing it would record revenue nobody agreed, and finding
            // out on the second of three bookings would roll the whole
            // completion back with an error naming a state machine instead
            // of a customer.
            foreach ($travelling as $booking) {
                if (! $booking->status->canTransitionTo(JourneyBookingStatus::Completed)) {
                    throw JourneyDepartureException::completionNeedsConfirmedBookings($booking);
                }
            }

            // The bookings first, then the departure. Either order would be
            // atomic, but completing the customers first means the earning is
            // never frozen against an operation whose bookings refused to
            // move.
            foreach ($travelling as $booking) {
                $this->completeBooking->asPartOf($departure, $booking, $admin);
            }

            // Computed BEFORE the status moves, from the bookings as they
            // travelled: the budget of the operation that just ran.
            $snapshot = $this->costing->snapshotFor($departure);

            $departure->forceFill([
                'status' => JourneyDepartureStatus::Completed,
                'completed_at' => now(),
                'completed_by_admin_id' => $admin->getKey(),
                'completed_driver_id' => $departure->driver_id,
                'transportation_fee_earned_egp' => Egp::of($departure->agreed_transportation_fee_egp),
                // Only if nothing has fixed it yet: a rate established when
                // the expenses were recorded is already historical and must
                // not be moved by today's configuration.
                'reporting_egp_per_usd' => $departure->reporting_egp_per_usd ?? $departure->reportingRate(),
                'estimate_snapshot' => $snapshot,
                'estimate_frozen_at' => $snapshot === null ? null : now(),
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();

            $departure->refresh();

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'completed_driver_id' => $departure->completed_driver_id,
                    'transportation_fee_earned_egp' => $departure->transportation_fee_earned_egp,
                    'currency' => Egp::CURRENCY,
                    'reporting_egp_per_usd' => $departure->reporting_egp_per_usd,
                    'bookings_completed' => $travelling
                        ->map(fn (JourneyBooking $booking): string => $booking->reference)
                        ->values()->all(),
                    // Null when the budget could not be worked out at all.
                    // Recorded as null rather than omitted, so the trail
                    // distinguishes "no budget was frozen" from "nobody
                    // looked".
                    'estimate_frozen_total_egp' => $snapshot['total_egp'] ?? null,
                    // Said plainly in the trail: completing a departure is
                    // not a statement that anybody paid or was paid.
                    'transportation_fee_paid' => $departure->isTransportationFeePaid(),
                    'tour_guide_paid' => $departure->isTourGuidePaid(),
                ])
                ->log('journey_departure.completed');

            return $departure;
        });
    }
}
