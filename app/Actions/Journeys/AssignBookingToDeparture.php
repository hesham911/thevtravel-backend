<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use Illuminate\Support\Facades\DB;

/**
 * Puts a booking onto an operational departure.
 *
 * Three shapes of operation, one mechanism. A departure is simply the real
 * journey that runs, and every booking needs one: the driver, the guide and
 * their fees belong to the operation, so a booking with no departure has
 * nobody driving it and no obligation anybody can see.
 *
 *   one booking alone      a standalone operation. A private booking's own
 *                          van, or a single group booking. Nothing special
 *                          about it and no separate data model: a departure
 *                          with one passenger list.
 *   several group bookings the merge — parties who agreed to share.
 *   a private booking on a
 *   shared departure       allowed only with a recorded authorization, since
 *                          that customer was sold an exclusive vehicle. Their
 *                          type, price, quotation and breakdown are untouched;
 *                          only the operation is shared.
 *
 * What it does NOT do, and this is the part worth being certain of: it does
 * not touch the booking's price, its discounts, the exchange rate it was
 * priced at, or its status. Merging is an operational act about which van
 * leaves at seven in the morning. The customer's financial record was fixed
 * when their booking was created and nothing here is allowed near it. The
 * only column this action writes on the booking is
 * `journey_departure_id`.
 *
 * Every rule below is enforced here rather than in Filament, because
 * Filament is one caller: a crafted Livewire request, a console command and
 * a future API all reach the same refusals.
 *
 *   same journey          a departure carries one journey
 *   same date             one van, one morning
 *   exclusivity respected a private booking shares only with a recorded
 *                         authorization, and a group booking is never added
 *                         to a private customer's van without one either
 *   not already assigned  reassignment is explicit, so the departure it
 *                         leaves can be reviewed
 *   eligible status       a cancelled or completed booking is not
 *                         operational material
 *   open departure        a completed or cancelled departure is history
 *   fits the largest van  there is one vehicle per departure
 *
 * Concurrency. Two administrators assigning two bookings of four to a
 * departure that already holds nine would each compute thirteen and both
 * succeed, leaving seventeen travellers and no van that holds them. The
 * departure row is locked FOR UPDATE and the party is recounted from the
 * locked rows inside the transaction, so the second one waits and then
 * fails the capacity check it would otherwise have passed.
 */
class AssignBookingToDeparture
{
    public function __construct(private readonly JourneyDepartureCosting $costing) {}

    /**
     * @param  array{authorization_note?: string|null}  $sharing  the recorded
     *                                                            reason a private booking may share
     */
    public function handle(Admin $admin, JourneyDeparture $departure, JourneyBooking $booking, array $sharing = []): JourneyDeparture
    {
        if (! $admin->can('assign', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        $note = trim((string) ($sharing['authorization_note'] ?? ''));

        $this->assertBookingIsMergeable($departure, $booking, $note);

        $projection = DB::transaction(function () use ($departure, $booking, $admin, $note): array {
            $lockedBooking = JourneyBooking::query()
                ->whereKey($booking->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedDeparture = JourneyDeparture::query()
                ->whereKey($departure->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertBookingIsMergeable($lockedDeparture, $lockedBooking, $note);

            // Counted from the locked rows rather than from the in-memory
            // relation, which is what makes the capacity check hold under
            // concurrency.
            $onBoard = (int) JourneyBooking::query()
                ->where('journey_departure_id', $lockedDeparture->getKey())
                ->where('status', '!=', JourneyBookingStatus::Cancelled->value)
                ->orderBy('id')->lockForUpdate()
                ->get()
                ->sum(fn (JourneyBooking $item): int => $item->total_travellers);

            $projection = $this->costing->projectWith($lockedDeparture, $lockedBooking);
            $combined = $onBoard + $lockedBooking->total_travellers;
            $largestVehicle = VehicleCategory::Minibus->maxCapacity();

            if ($combined > $largestVehicle) {
                throw JourneyDepartureException::capacityExceeded($combined, $largestVehicle);
            }

            // Only the link, and — where the operation is shared against an
            // exclusive agreement — the record of who allowed it and why.
            // Never the type, the price, the quotation or the breakdown.
            $shares = $lockedBooking->booking_type === JourneyBookingType::Private
                && $this->isOccupied($lockedDeparture, $lockedBooking);

            $lockedBooking->forceFill([
                'journey_departure_id' => $lockedDeparture->getKey(),
                ...($shares ? [
                    'shared_departure_authorized_at' => now(),
                    'shared_departure_authorized_by_admin_id' => $admin->getKey(),
                    'shared_departure_authorization_note' => $note,
                ] : []),
            ])->save();

            // The vehicle is NOT written here. While no administrator has
            // recorded one, it is derived from the combined party every time
            // it is read (see JourneyDeparture::operationalVehicle), so a
            // merge from eight to nine shows the minibus it now needs
            // without this action having to keep a second copy of a figure
            // the bookings already determine.
            //
            // Once an administrator HAS recorded a vehicle, their choice
            // stands — they may have hired a larger one deliberately — and a
            // merge that outgrows it is flagged for them to deal with rather
            // than silently changed behind them.
            $attributes = ['updated_by_admin_id' => $admin->id];

            if ($lockedDeparture->vehicle_category !== null
                && $combined > $lockedDeparture->vehicle_category->maxCapacity()) {
                $attributes['needs_review_at'] = now();
                $attributes['review_reason'] = __('admin.journey_departures.review_reason_vehicle_undersized');
            }

            $lockedDeparture->forceFill($attributes)->save();

            return $projection;
        }, attempts: 3);

        $departure->refresh()->load(['journey', 'bookings']);

        activity('journeys')
            ->performedOn($departure)
            ->causedBy($admin)
            ->withProperties([
                'booking_reference' => $booking->reference,
                'booking_id' => $booking->getKey(),
                'travellers_added' => $booking->total_travellers,
                'passengers_before' => $projection['passengers_before'],
                'passengers_after' => $projection['passengers_after'],
                'vehicle_before' => $projection['vehicle_before']?->value,
                'vehicle_after' => $projection['vehicle_after']?->value,
                // The profit figures as they stood when the decision was
                // made. Recomputing them later would use whatever the costs
                // and the rate are then, which is a different question.
                'estimated_profit_before' => $projection['profit_before'],
                'estimated_profit_after' => $projection['profit_after'],
            ])
            ->log('journey_departure.booking_assigned');

        return $departure;
    }

    /**
     * The rules that can be decided without a lock. Re-checked inside the
     * transaction where a concurrent write could invalidate them.
     */
    private function assertBookingIsMergeable(JourneyDeparture $departure, JourneyBooking $booking, string $note): void
    {
        if (! $departure->status->acceptsAssignmentChanges()) {
            throw JourneyDepartureException::departureClosed();
        }

        if ($booking->journey_id !== $departure->journey_id) {
            throw JourneyDepartureException::differentJourney();
        }

        if (! $booking->travel_date->isSameDay($departure->departure_date)) {
            throw JourneyDepartureException::differentDate();
        }

        // A booking with no recorded type predates the Private/Group choice.
        // Somebody has to decide what their booking is before it can be put
        // on a van, because the type decides whether it may be shared.
        if ($booking->booking_type === null) {
            throw JourneyDepartureException::notAGroupBooking($booking);
        }

        if ($booking->status->isFinal() || ! $booking->booking_type->accepts($booking->total_travellers)) {
            throw JourneyDepartureException::bookingNotEligible($booking);
        }

        if ($booking->journey_departure_id !== null) {
            throw JourneyDepartureException::alreadyAssigned($booking);
        }

        // Exclusivity, in both directions. A private customer bought a van to
        // themselves: putting them on an occupied one, or putting anybody else
        // on theirs, contradicts what was sold and needs a person to say why.
        if ($booking->booking_type === JourneyBookingType::Private
            && $this->isOccupied($departure, $booking) && $note === '') {
            throw JourneyDepartureException::sharingNeedsAuthorization($booking);
        }

        if ($this->carriesPrivateBooking($departure, $booking) && $note === '') {
            throw JourneyDepartureException::departureIsExclusive($booking);
        }
    }

    /**
     * Whether anybody else is already travelling on this departure, ignoring
     * the booking being added and the cancelled ones.
     */
    private function isOccupied(JourneyDeparture $departure, JourneyBooking $booking): bool
    {
        return JourneyBooking::query()
            ->where('journey_departure_id', $departure->getKey())
            ->whereKeyNot($booking->getKey())
            ->where('status', '!=', JourneyBookingStatus::Cancelled->value)
            ->exists();
    }

    /** Whether a private customer's exclusive van is already out on this departure. */
    private function carriesPrivateBooking(JourneyDeparture $departure, JourneyBooking $booking): bool
    {
        return JourneyBooking::query()
            ->where('journey_departure_id', $departure->getKey())
            ->whereKeyNot($booking->getKey())
            ->where('status', '!=', JourneyBookingStatus::Cancelled->value)
            ->where('booking_type', JourneyBookingType::Private->value)
            ->exists();
    }
}
