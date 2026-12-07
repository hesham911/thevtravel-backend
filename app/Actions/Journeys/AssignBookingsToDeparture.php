<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use Illuminate\Support\Facades\DB;

/**
 * Puts several bookings onto one departure as a single administrative act.
 *
 * Why this exists
 * ---------------
 * Merging *n* parties used to be *n* open-select-submit cycles, each one its
 * own modal and its own write. Two frictions came out of that: the
 * administrator could not see what the combined party would be until after
 * they had committed part of it, and a set that did not fit could be
 * discovered half-applied — three bookings on the van and the fourth
 * refused, with nothing saying so afterwards except the head count.
 *
 * What it is NOT
 * --------------
 * It is not a second set of assignment rules. Every rule — the journey, the
 * date, the commercial state, exclusivity, duplicate assignment, capacity,
 * the row locks — stays in AssignBookingToDeparture, which this calls once
 * per booking. This class contributes exactly two things: one transaction
 * around the set, and a deterministic order.
 *
 * All or nothing
 * --------------
 * The whole set is wrapped in one transaction. Each inner call runs as a
 * savepoint, so the first refusal — a booking that is already somewhere
 * else, a private customer's van somebody tried to fill, a party that
 * outgrows the minibus — rolls the entire set back and the message names the
 * booking that caused it. A half-merged departure is never left behind for
 * somebody to find later.
 *
 * Capacity, incidentally, needs no arithmetic here. The inner action counts
 * the party from the locked rows each time, so the fourth booking of a set
 * is checked against the three already added inside this same transaction —
 * the combined set is validated by construction rather than by a second
 * calculation that could disagree with the first.
 */
class AssignBookingsToDeparture
{
    public function __construct(private readonly AssignBookingToDeparture $assign) {}

    /**
     * @param  list<int|string>  $bookingIds
     * @param  array{authorization_note?: string|null}  $sharing  the recorded
     *                                                            reason a private booking may share
     * @return array{references: list<string>, travellers: int}
     */
    public function handle(
        Admin $admin,
        JourneyDeparture $departure,
        array $bookingIds,
        array $sharing = [],
    ): array {
        if (! $admin->can('assign', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        $ids = array_values(array_unique(array_filter($bookingIds, fn (mixed $id): bool => filled($id))));

        if ($ids === []) {
            throw new JourneyDepartureException(__('admin.journey_departures.error_no_bookings_selected'));
        }

        $applied = DB::transaction(function () use ($admin, $departure, $ids, $sharing): array {
            $applied = [];

            // By id, so two administrators submitting overlapping sets take
            // the same locks in the same order and the second waits instead
            // of deadlocking against the first.
            foreach (JourneyBooking::query()->whereKey($ids)->orderBy('id')->get() as $booking) {
                $this->assign->handle($admin, $departure, $booking, $sharing);

                $applied[] = $booking;
            }

            if (count($applied) !== count($ids)) {
                // An id that matches no booking. Refused rather than
                // quietly skipped: the administrator chose it from a list,
                // so its disappearance is something they need to know about.
                throw new JourneyDepartureException(__('admin.journey_departures.error_booking_missing'));
            }

            return $applied;
        });

        $departure->refresh()->load(['journey', 'bookings', 'bookings.children']);

        $references = array_map(fn (JourneyBooking $booking): string => (string) $booking->reference, $applied);
        $travellers = array_sum(array_map(
            fn (JourneyBooking $booking): int => $booking->total_travellers,
            $applied,
        ));

        // One trail entry for the decision, beside the per-booking entries
        // the inner action writes. The set is the thing that was decided:
        // which parties travel together, and in what van.
        if (count($applied) > 1) {
            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'booking_references' => $references,
                    'bookings_assigned' => count($applied),
                    'travellers_added' => $travellers,
                    'passengers_after' => $departure->passengerCount(),
                    'vehicle_after' => $departure->operationalVehicle()?->value,
                ])
                ->log('journey_departure.bookings_assigned');
        }

        return ['references' => $references, 'travellers' => $travellers];
    }
}
