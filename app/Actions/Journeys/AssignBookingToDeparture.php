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
 * Puts a Group booking onto an operational departure — the merge.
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
 *   Group only            a Private booking was sold an exclusive vehicle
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

    public function handle(Admin $admin, JourneyDeparture $departure, JourneyBooking $booking): JourneyDeparture
    {
        if (! $admin->can('assign', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        $this->assertBookingIsMergeable($departure, $booking);

        $projection = $this->costing->projectWith($departure, $booking);

        DB::transaction(function () use ($departure, $booking): void {
            // Locked first, and in this order everywhere, so two concurrent
            // assignments cannot deadlock against each other.
            $lockedDeparture = JourneyDeparture::query()
                ->whereKey($departure->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedBooking = JourneyBooking::query()
                ->whereKey($booking->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            // Re-checked under the lock, not merely re-read: between the
            // check above and this transaction another administrator may
            // have assigned this very booking elsewhere.
            if ($lockedBooking->journey_departure_id !== null) {
                throw JourneyDepartureException::alreadyAssigned($lockedBooking);
            }

            if (! $lockedDeparture->status->acceptsAssignmentChanges()) {
                throw JourneyDepartureException::departureClosed();
            }

            // Counted from the locked rows rather than from the in-memory
            // relation, which is what makes the capacity check hold under
            // concurrency.
            $onBoard = (int) JourneyBooking::query()
                ->where('journey_departure_id', $lockedDeparture->getKey())
                ->where('status', '!=', JourneyBookingStatus::Cancelled->value)
                ->lockForUpdate()
                ->selectRaw('COALESCE(SUM(adults_count + children_count), 0) as travellers')
                ->value('travellers');

            $combined = $onBoard + $lockedBooking->total_travellers;
            $largestVehicle = VehicleCategory::Minibus->maxCapacity();

            if ($combined > $largestVehicle) {
                throw JourneyDepartureException::capacityExceeded($combined, $largestVehicle);
            }

            $lockedBooking->forceFill(['journey_departure_id' => $lockedDeparture->getKey()])->save();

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
            $attributes = ['updated_by_admin_id' => auth('admin')->id()];

            if ($lockedDeparture->vehicle_category !== null
                && $combined > $lockedDeparture->vehicle_category->maxCapacity()) {
                $attributes['needs_review_at'] = now();
                $attributes['review_reason'] = __('admin.journey_departures.review_reason_vehicle_undersized');
            }

            $lockedDeparture->forceFill($attributes)->save();
        });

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
     * The merge rules that can be decided without a lock. Re-checked inside
     * the transaction where a concurrent write could invalidate them.
     */
    private function assertBookingIsMergeable(JourneyDeparture $departure, JourneyBooking $booking): void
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
        // It is not assumed to be shareable: the customer never agreed to
        // share, so somebody has to decide what their booking is first.
        if ($booking->booking_type !== JourneyBookingType::Group) {
            throw JourneyDepartureException::notAGroupBooking($booking);
        }

        if ($booking->status->isFinal()) {
            throw JourneyDepartureException::bookingNotEligible($booking);
        }

        if ($booking->journey_departure_id !== null) {
            throw JourneyDepartureException::alreadyAssigned($booking);
        }
    }
}
