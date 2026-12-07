<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a journey booking.
 *
 * Only an authorised administrator cancels: there is no public endpoint for
 * it, because a cancellation is a conversation that someone has to record.
 *
 * What a cancellation does NOT do, deliberately:
 *
 *   - it charges nobody. A cancellation inside the free-notice window is
 *     recorded as such and nothing more. The late-cancellation policy has
 *     not been decided, and inventing a fee here would take money from a
 *     customer on a rule the company never agreed.
 *   - it refunds nobody and reverses nothing. A collection already
 *     recorded stays recorded: the driver really is holding that cash, and
 *     deleting the row would hide it.
 *   - it does not recover the guide's payment. If the company has already
 *     paid the guide, that payment happened. Getting it back is a separate,
 *     explicit financial operation, not a side effect of this one.
 *
 *   - it does not touch the operational departure the booking was merged
 *     into. The booking stays attached, because which van it was on is
 *     worth knowing afterwards, and it stops counting toward the party and
 *     the revenue because the person is not coming. What it DOES do is flag
 *     that departure for review: four travellers dropping out of a nine-
 *     seat minibus may mean a smaller van, a different guide, or a departure
 *     that no longer fills. That is a decision for an operator, and
 *     cancelling a booking is not the moment to make it for them.
 *
 * What it does record is whether the free-cancellation notice was given,
 * frozen at this moment. Stored rather than derived later because the
 * travel date it is measured against was itself editable earlier in the
 * booking's life, and a historical fact must not change when a date does.
 */
class CancelJourneyBooking
{
    public function handle(JourneyBooking $booking, Admin $admin, string $reason): JourneyBooking
    {
        if (! $admin->can('cancel', $booking)) {
            throw JourneyBookingException::unauthorized();
        }

        if (! $booking->status->canTransitionTo(JourneyBookingStatus::Cancelled)) {
            throw JourneyBookingException::invalidTransition($booking->status, JourneyBookingStatus::Cancelled);
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw JourneyBookingException::cancellationNeedsReason();
        }

        $cancelledAt = now();
        [$freeNotice, $departure] = DB::transaction(function () use ($booking, $admin, $reason, $cancelledAt): array {
            $booking->refreshForUpdate();

            if (! $booking->status->canTransitionTo(JourneyBookingStatus::Cancelled)) {
                throw JourneyBookingException::invalidTransition($booking->status, JourneyBookingStatus::Cancelled);
            }

            $freeNotice = $booking->hasFreeCancellationNotice($cancelledAt);
            $departure = $booking->journey_departure_id === null ? null
                : $booking->departure()->lockForUpdate()->first();
            $booking->forceFill([
                'status' => JourneyBookingStatus::Cancelled,
                'cancelled_at' => $cancelledAt,
                'cancelled_by_admin_id' => $admin->getKey(),
                'cancellation_reason' => $reason,
                'cancelled_with_free_notice' => $freeNotice,
            ])->save();

            // Flagged, never rearranged. The departure's vehicle, guide and
            // other bookings are left exactly as they are; a person decides
            // whether the van is still the right one.
            if ($departure !== null && $departure->status->acceptsAssignmentChanges()) {
                $departure->forceFill([
                    'needs_review_at' => $cancelledAt,
                    'review_reason' => __('admin.journey_departures.review_reason_booking_cancelled', [
                        'reference' => $booking->reference,
                    ]),
                ])->save();
            }

            return [$freeNotice, $departure];
        });

        activity('journeys')
            ->performedOn($booking)
            ->causedBy($admin)
            ->withProperties([
                'reference' => $booking->reference,
                'reason' => $reason,
                'travel_date' => $booking->travel_date->toDateString(),
                'cancelled_with_free_notice' => $freeNotice,
                'notice_hours' => JourneyBooking::FREE_CANCELLATION_NOTICE_HOURS,
                // Both are left exactly as they were; the trail says so.
                // The guide's fee belongs to the departure, which may still
                // be carrying other customers: one party dropping out
                // neither discharges nor recovers it.
                'tour_guide_paid' => $departure?->isTourGuidePaid() ?? false,
                'customer_collection_recorded' => $booking->isCustomerCollected(),
                // Left attached and flagged, not detached: see above.
                'departure_reference' => $departure?->reference,
                'departure_flagged_for_review' => $departure !== null
                    && $departure->status->acceptsAssignmentChanges(),
            ])
            ->log('journey_booking.cancelled');

        return $booking->refresh();
    }
}
