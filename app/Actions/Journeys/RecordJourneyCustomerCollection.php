<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records that the driver took the journey's full price from the customer
 * in cash, at the start of the journey.
 *
 * The only thing in the system that says a journey customer paid. It is
 * never inferred: an agreed price is an agreement, a completed journey is
 * an operational fact, and neither is evidence of money.
 *
 * The rules are the transportation module's, for the same reasons:
 *
 *   - a cancelled booking is refused. There is nothing to collect on a
 *     journey that was written off.
 *   - no agreed price is refused. Without one there is no figure to check
 *     the cash against, and the point of this record is that it matches.
 *   - no driver is refused. Cash is attributed to the person holding it.
 *   - an amount other than the agreed price is refused. One full collection
 *     per booking; a different figure is a mistake, not a part payment.
 *   - a second collection is refused by the unique index as well as by the
 *     check, because two concurrent submissions would both pass a check.
 *
 * `driver_id` is frozen onto the row: the driver who ran the journey once
 * it is completed, otherwise the one currently assigned. Reassigning the
 * booking later cannot move one driver's cash liability onto another who
 * never held the money.
 */
class RecordJourneyCustomerCollection
{
    /**
     * @param  array{amount?: numeric-string|float|int|null, collected_at?: string|CarbonInterface|null, notes?: string|null}  $data
     */
    public function handle(JourneyBooking $booking, Admin $admin, array $data = []): JourneyCustomerCollection
    {
        if (! $admin->can('create', JourneyCustomerCollection::class)) {
            throw JourneyFinanceException::unauthorized();
        }

        return DB::transaction(function () use ($booking, $admin, $data): JourneyCustomerCollection {
            $booking->refreshForUpdate();

            if ($booking->status === JourneyBookingStatus::Cancelled) {
                throw JourneyFinanceException::collectionOnCancelledBooking();
            }

            $expected = Money::parse($booking->final_price_amount);

            if ($expected === null) {
                throw JourneyFinanceException::collectionNeedsAgreedPrice();
            }

            $driverId = $booking->completed_driver_id ?? $booking->driver_id;

            if ($driverId === null) {
                throw JourneyFinanceException::collectionNeedsDriver();
            }

            if ($booking->isCustomerCollected()) {
                throw JourneyFinanceException::collectionAlreadyRecorded();
            }

            $amount = Money::parse($data['amount'] ?? null) ?? $expected;

            if (Money::compare($amount, $expected) !== 0) {
                throw JourneyFinanceException::collectionAmountMismatch(
                    Money::formatWithCurrency($expected),
                    Money::formatWithCurrency($amount),
                );
            }

            $collectedAt = filled($data['collected_at'] ?? null)
                ? Carbon::parse($data['collected_at'])->setTimezone(config('app.timezone'))
                : now();

            $driver = Driver::withTrashed()->findOrFail($driverId);

            try {
                $collection = JourneyCustomerCollection::query()->create([
                    'journey_booking_id' => $booking->getKey(),
                    'driver_id' => $driver->getKey(),
                    'amount' => $amount,
                    // Always USD, like the transfer collections beside it.
                    'currency' => Money::CURRENCY,
                    'collected_at' => $collectedAt,
                    'recorded_by_admin_id' => $admin->getKey(),
                    'notes' => $data['notes'] ?? null,
                ]);
            } catch (UniqueConstraintViolationException) {
                // The unique index on journey_booking_id is the authority: a
                // concurrent submission got there first.
                throw JourneyFinanceException::collectionAlreadyRecorded();
            }

            activity('journeys')
                ->performedOn($collection)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'journey_booking_id' => $booking->getKey(),
                    'driver_id' => $driver->getKey(),
                    'amount' => $amount,
                    'currency' => $booking->currency,
                    'collected_at' => $collectedAt->toDateTimeString(),
                ])
                ->log('journey_collection.recorded');

            return $collection;
        });
    }
}
