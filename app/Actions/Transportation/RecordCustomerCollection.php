<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationCustomerCollection;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records that the driver took the fare from the customer in cash.
 *
 * The only thing in the system that says a customer paid. It is never
 * inferred: a confirmed price is an agreement, a completed trip is an
 * operational fact, and neither is evidence of money. An administrator makes
 * this entry because they know the cash was handed over.
 *
 * What is refused, and why each matters:
 *
 *   - a cancelled booking. There is no fare to collect on a trip that was
 *     written off, and a collection recorded afterwards would create a
 *     liability nobody agreed to. (A cancellation AFTER a legitimate
 *     collection is a different situation — see RecordCollectionRefund.)
 *   - no agreed price. Without one there is no amount to check the cash
 *     against, and the whole point of this record is that it matches.
 *   - no driver. Cash has to be attributed to the person holding it.
 *   - an amount that is not the agreed fare. This release supports one
 *     full-fare collection per booking; a part payment is not something the
 *     operation does, so a mismatch is a mistake rather than a partial.
 *   - a second collection on the same booking. Enforced by the unique index
 *     rather than only by the check below: two concurrent submissions of the
 *     same modal would both pass a read-then-write check, and the database
 *     refusal is translated into the same administrative message.
 *
 * `driver_id` is frozen onto the row. It is the driver who ran the trip once
 * it is completed, otherwise the one currently assigned — and once written
 * it never changes, so reassigning the booking later cannot move one
 * driver's cash liability onto another who never held the money.
 *
 * Collection and completion stay separate events in both directions. A fare
 * may be collected before the trip runs (the usual case — the driver is paid
 * up front), and a completed trip may sit with no collection recorded, which
 * the dashboard flags rather than assuming either way.
 */
class RecordCustomerCollection
{
    /**
     * @param  array{amount_usd?: numeric-string|float|int|null, collected_at?: string|CarbonInterface|null, notes?: string|null}  $data
     */
    public function handle(TransportationBooking $booking, Admin $admin, array $data = []): TransportationCustomerCollection
    {
        return DB::transaction(function () use ($booking, $admin, $data): TransportationCustomerCollection {
            $booking->refreshForUpdate();
            if (! $admin->can('create', TransportationCustomerCollection::class)) {
                throw TransportationFinanceException::unauthorized();
            }

            if ($booking->status === TransportationBookingStatus::Cancelled) {
                throw TransportationFinanceException::collectionOnCancelledBooking();
            }

            if ($booking->confirmed_price_usd === null) {
                throw TransportationFinanceException::collectionNeedsConfirmedPrice();
            }

            $driverId = $booking->collectingDriverId();

            if ($driverId === null) {
                throw TransportationFinanceException::collectionNeedsDriver();
            }

            if ($booking->hasRecordedCollection()) {
                throw TransportationFinanceException::collectionAlreadyRecorded();
            }

            $expected = Money::of($booking->confirmed_price_usd);
            // The amount is optional in the payload precisely because it can only
            // ever be the agreed fare: a caller that omits it gets the fare, and
            // one that sends something else is told what it should have been
            // rather than having the figure silently corrected.
            $amount = Money::parse($data['amount_usd'] ?? null) ?? $expected;

            if (Money::compare($amount, $expected) !== 0) {
                throw TransportationFinanceException::collectionAmountMismatch(
                    Money::formatWithCurrency($expected),
                    Money::formatWithCurrency($amount),
                );
            }

            $collectedAt = isset($data['collected_at']) && filled($data['collected_at'])
                ? Carbon::parse($data['collected_at'])->setTimezone(config('app.timezone'))
                : now();

            $driver = Driver::withTrashed()->findOrFail($driverId);

            try {
                $collection = TransportationCustomerCollection::query()->create([
                    'transportation_booking_id' => $booking->getKey(),
                    'driver_id' => $driver->getKey(),
                    'amount_usd' => $amount,
                    'currency' => 'USD',
                    'collected_at' => $collectedAt,
                    'recorded_by_admin_id' => $admin->getKey(),
                    'notes' => $data['notes'] ?? null,
                ]);
            } catch (UniqueConstraintViolationException) {
                // The unique index on transportation_booking_id is the authority:
                // a concurrent submission got there first.
                throw TransportationFinanceException::collectionAlreadyRecorded();
            }

            activity('transportation')
                ->performedOn($collection)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'transportation_booking_id' => $booking->getKey(),
                    'driver_id' => $driver->getKey(),
                    'amount_usd' => $amount,
                    'collected_at' => $collectedAt->toDateTimeString(),
                ])
                ->log('transportation_collection.recorded');

            return $collection;
        });
    }
}
