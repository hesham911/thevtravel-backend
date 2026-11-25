<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\TransportationBooking;
use App\Models\TransportationSetting;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\DB;

/**
 * Marks a trip as run, and freezes the driver's earning on it.
 *
 * Requires an assigned, still-active driver: somebody drove the car, and the
 * booking has to be able to name them. That driver becomes
 * `completed_driver_id` and never changes again, even if the booking's own
 * `driver_id` is later edited — a settlement months from now has to pay the
 * driver who actually did the trip.
 *
 * Completion is the moment a commission is EARNED, and it is the only
 * moment: a cancelled booking never earns one, whatever price it carried.
 * The percentage in force right now is read from the global setting and
 * written onto the booking together with the amount it produces, so the
 * earning is a snapshot and not a calculation repeated later. Changing the
 * global rate afterwards affects future completions only; nothing can
 * rewrite what this trip paid.
 *
 * If no percentage is configured, completion FAILS. A missing rate is not
 * 0%: treating it as zero would silently and permanently write a driver's
 * earnings away at the one moment they are recorded, and the error asks an
 * administrator to set the rate first.
 *
 * Re-completion cannot happen, and so cannot double an earning: Completed is
 * terminal in the status machine (see TransportationBookingStatus), so the
 * transition check at the top refuses a second pass before any money is
 * touched.
 *
 * Completion still says nothing about the customer having paid. That is a
 * collection record, which is a separate event in both directions — see
 * RecordCustomerCollection. What completion does check is that the two do
 * not contradict each other: if the fare was already collected and recorded
 * against a different driver, this refuses rather than quietly leaving one
 * driver holding the cash while another is owed the commission.
 *
 * The status change and the commission snapshot are one transaction. A
 * completed booking without its earning, or an earning on a booking that is
 * not completed, are both states the ledger would misread.
 */
class CompleteTransportationBooking
{
    public function handle(TransportationBooking $booking, Admin $admin): TransportationBooking
    {
        return DB::transaction(function () use ($booking, $admin): TransportationBooking {
            $booking->refreshForUpdate();
            $target = TransportationBookingStatus::Completed;

            if (! $booking->status->canTransitionTo($target)) {
                throw TransportationBookingException::invalidTransition($booking->status, $target);
            }

            $driver = $booking->driver;

            if ($driver === null) {
                throw TransportationBookingException::driverRequired();
            }

            if (! $driver->isAssignable()) {
                throw TransportationBookingException::driverNotAssignable($driver->name);
            }

            if ($booking->confirmed_price_usd === null) {
                throw TransportationBookingException::priceRequired();
            }

            // A fare already collected names the driver who took the money. If
            // that is not the driver now completing the trip, the discrepancy is
            // an accounting question — which of them is holding the cash — and
            // has to be resolved by an administrator, not guessed here.
            $collection = $booking->customerCollection;

            if ($collection !== null && $collection->driver_id !== $driver->getKey()) {
                throw TransportationFinanceException::collectingDriverMismatch(
                    $collection->driver->name,
                    $driver->name,
                );
            }

            $percentage = TransportationSetting::commissionPercentage();

            if ($percentage === null) {
                throw TransportationFinanceException::commissionNotConfigured();
            }

            $commission = Money::percentageOf($booking->confirmed_price_usd, $percentage);
            $previous = $booking->status;

            $booking->forceFill([
                'status' => $target,
                'completed_at' => now(),
                'completed_by_admin_id' => $admin->getKey(),
                'completed_driver_id' => $driver->getKey(),
                'driver_commission_percentage' => $percentage,
                'driver_commission_amount_usd' => $commission,
            ])->save();

            activity('transportation')
                ->performedOn($booking)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'from' => $previous->value,
                    'to' => $target->value,
                    'completed_driver_id' => $driver->getKey(),
                    'driver_commission_percentage' => $percentage,
                    'driver_commission_amount_usd' => $commission,
                ])
                ->log('transportation_booking.completed');

            return $booking;
        });
    }
}
