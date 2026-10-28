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
        $freeNotice = $booking->hasFreeCancellationNotice($cancelledAt);

        DB::transaction(function () use ($booking, $admin, $reason, $cancelledAt, $freeNotice): void {
            $booking->forceFill([
                'status' => JourneyBookingStatus::Cancelled,
                'cancelled_at' => $cancelledAt,
                'cancelled_by_admin_id' => $admin->getKey(),
                'cancellation_reason' => $reason,
                'cancelled_with_free_notice' => $freeNotice,
            ])->save();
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
                'tour_guide_paid' => $booking->isTourGuidePaid(),
                'customer_collection_recorded' => $booking->isCustomerCollected(),
            ])
            ->log('journey_booking.cancelled');

        return $booking->refresh();
    }
}
