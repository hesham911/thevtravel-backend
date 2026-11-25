<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use Illuminate\Support\Facades\DB;

class ReassignBookingFromCancelledDeparture
{
    public function __construct(private readonly AssignBookingToDeparture $assign) {}

    public function handle(Admin $admin, JourneyDeparture $source, JourneyDeparture $target, JourneyBooking $booking): JourneyDeparture
    {
        if (! $admin->can('assign', $source) || ! $admin->can('assign', $target)) {
            throw JourneyDepartureException::unauthorized();
        }

        return DB::transaction(function () use ($admin, $source, $target, $booking): JourneyDeparture {
            $booking->refreshForUpdate();
            $departures = JourneyDeparture::query()->whereKey([$source->id, $target->id])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $old = $departures->get($source->id);
            $new = $departures->get($target->id);

            if ($old === null || $new === null || $old->id === $new->id
                || $old->status !== JourneyDepartureStatus::Cancelled) {
                throw new JourneyDepartureException(__('admin.journey_departures.reassign_cancelled_only'));
            }
            if ($booking->journey_departure_id !== $old->id) {
                throw JourneyDepartureException::notOnThisDeparture($booking);
            }

            $onBoard = JourneyBooking::query()->where('journey_departure_id', $new->id)
                ->where('status', '!=', 'cancelled')->orderBy('id')->lockForUpdate()->get();
            $combined = (int) $onBoard->sum(fn (JourneyBooking $item): int => $item->total_travellers) + $booking->total_travellers;
            $capacity = $new->vehicle_category?->maxCapacity() ?? VehicleCategory::Minibus->maxCapacity();
            if ($combined > $capacity) {
                throw JourneyDepartureException::capacityExceeded($combined, $capacity);
            }

            $booking->forceFill(['journey_departure_id' => null])->save();
            $this->assign->handle($admin, $new, $booking);

            activity('journeys')->performedOn($old)->causedBy($admin)
                ->withProperties(['booking_id' => $booking->id, 'target_departure_id' => $new->id])
                ->log('journey_departure.booking_reassigned_out');

            activity('journeys')->performedOn($booking)->causedBy($admin)
                ->withProperties([
                    'source_departure_id' => $old->id,
                    'source_departure_reference' => $old->reference,
                    'target_departure_id' => $new->id,
                    'target_departure_reference' => $new->reference,
                    'booking_id' => $booking->id,
                ])->log('journey_departure.booking_reassigned');

            return $new->refresh();
        }, attempts: 3);
    }
}
