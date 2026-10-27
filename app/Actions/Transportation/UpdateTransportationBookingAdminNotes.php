<?php

namespace App\Actions\Transportation;

use App\Models\Admin;
use App\Models\TransportationBooking;

/**
 * Updates the internal note on a booking.
 *
 * Allowed at any point in the lifecycle, including on a completed or
 * cancelled booking: what is read-only once a trip is settled is its
 * operational detail — the trip, the price, the driver — not the team's
 * running commentary on it. A note is never shown to the customer and never
 * reaches the public API.
 */
class UpdateTransportationBookingAdminNotes
{
    public function handle(TransportationBooking $booking, Admin $admin, ?string $notes): TransportationBooking
    {
        $booking->forceFill(['admin_notes' => $notes])->save();

        activity('transportation')
            ->performedOn($booking)
            ->causedBy($admin)
            ->withProperties(['reference' => $booking->reference])
            ->log('transportation_booking.notes_updated');

        return $booking;
    }
}
