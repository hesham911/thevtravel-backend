<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Models\Admin;
use App\Models\TransportationBooking;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Confirms a booking: the price has been agreed with the customer and the
 * trip's date and time are final.
 *
 * Two things are required and neither is optional by design. A price,
 * because "confirmed" is the point from which the amount stops being a
 * conversation — and a positive one, since a free transfer is not something
 * this module models. And a finalized pickup time, because the time a guest
 * typed into a form is a request, not an agreement.
 *
 * Confirmation says nothing about a driver. A confirmed booking may sit
 * unassigned for as long as the dispatcher needs, and assignment is a
 * separate action precisely so neither waits on the other. It says nothing
 * about money having changed hands either: the price is what was agreed, not
 * what was collected.
 */
class ConfirmTransportationBooking
{
    /**
     * @param  array{price_usd: numeric-string|float|int, pickup_at: string|Carbon, return_at?: string|Carbon|null, admin_notes?: string|null}  $data
     */
    public function handle(TransportationBooking $booking, Admin $admin, array $data): TransportationBooking
    {
        return DB::transaction(function () use ($booking, $admin, $data): TransportationBooking {
            $booking->refreshForUpdate();
            $target = TransportationBookingStatus::Confirmed;

            if (! $booking->status->canTransitionTo($target)) {
                throw TransportationBookingException::invalidTransition($booking->status, $target);
            }

            $price = (float) $data['price_usd'];

            if ($price <= 0) {
                throw TransportationBookingException::priceRequired();
            }

            // setTimezone for the same reason the creating action does it: a
            // caller that sends an offset-bearing timestamp means the instant,
            // not the wall-clock digits. The dashboard's date picker sends an
            // offset-free string, where this is a no-op.
            $pickupAt = Carbon::parse($data['pickup_at'])->setTimezone(config('app.timezone'));

            // A one-way trip never carries a return leg, whatever the caller
            // passed. On a return trip the submitted time wins, falling back to
            // the one the guest asked for.
            //
            // The blank check matters: Carbon::parse(null) is "now", so parsing
            // first and testing for null afterwards would silently confirm a
            // return trip with a made-up return time instead of refusing it.
            $submittedReturnAt = $data['return_at'] ?? null;
            $returnAt = blank($submittedReturnAt)
                ? $booking->return_at
                : Carbon::parse($submittedReturnAt)->setTimezone(config('app.timezone'));

            if ($booking->isReturnTrip()) {
                // A return trip must still have a return leg after confirmation:
                // the agreed time is the one the driver is held to, and a return
                // trip without one cannot be dispatched.
                if ($returnAt === null) {
                    throw TransportationBookingException::returnDetailsRequired();
                }

                // "Finalized trip date and time" has to mean a coherent pair.
                // The dashboard's date picker enforces this too, but the rule
                // belongs here, where every caller passes through it.
                if ($returnAt->lessThanOrEqualTo($pickupAt)) {
                    throw TransportationBookingException::returnBeforePickup();
                }
            } else {
                $returnAt = null;
            }

            $previous = $booking->status;

            $booking->forceFill([
                'status' => $target,
                'confirmed_price_usd' => $price,
                'price_currency' => 'USD',
                'pickup_at' => $pickupAt,
                'return_at' => $returnAt,
                'confirmed_at' => now(),
                'confirmed_by_admin_id' => $admin->getKey(),
                // array_key_exists, not ??: an administrator who clears the
                // note in the confirm modal submits null, and ?? would hand the
                // old note straight back, making the field impossible to empty.
                'admin_notes' => array_key_exists('admin_notes', $data)
                    ? $data['admin_notes']
                    : $booking->admin_notes,
            ])->save();

            activity('transportation')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'from' => $previous->value,
                    'to' => $target->value,
                    'confirmed_price_usd' => number_format($price, 2, '.', ''),
                    'pickup_at' => $pickupAt->toDateTimeString(),
                    'return_at' => $returnAt?->toDateTimeString(),
                ])
                ->log('transportation_booking.confirmed');

            return $booking;
        });
    }
}
