<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\CollectionRecipient;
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
 * Records one payment received from a journey customer.
 *
 * The only thing in the system that says a journey customer paid anything.
 * It is never inferred: an agreed price is an agreement, a completed journey
 * is an operational fact, and neither is evidence of money.
 *
 * Many payments, not one
 * ----------------------
 * A customer may leave a deposit when they book, pay more while the
 * operation is being arranged, and settle the balance after travelling. The
 * previous model allowed exactly one collection per booking and demanded it
 * equal the full agreed price, which made an ordinary deposit impossible to
 * record at all. The booking's position is now derived from the series —
 * unpaid, part paid, paid — and the series is what is stored.
 *
 * Who received it decides whether a driver owes anything
 * -----------------------------------------------------
 * `received_by` is the financial fact, not a label. Money paid into the
 * office is revenue and nothing more; money handed to a driver is the
 * company's cash in somebody else's pocket, which is a receivable against
 * that driver until it is handed over. Recording every payment as the
 * driver's would invent a debt for every bank transfer the office takes.
 *
 * It therefore defaults to the COMPANY when the caller does not say. That is
 * the choice that cannot fabricate an obligation: the cost of getting it
 * wrong is a missing driver balance an administrator will notice, rather
 * than a debt against somebody who never held the money and has no way to
 * disprove it.
 *
 * A driver's receipt freezes that driver onto the row and never reads it
 * back through the departure, so reassigning the operation afterwards cannot
 * move one driver's cash liability onto another.
 *
 * What is refused, and why
 * -----------------------
 *   a cancelled booking       there is nothing to collect on a journey that
 *                             was written off.
 *   no payable price          without one there is nothing to check the
 *                             money against, which is the point of the
 *                             record.
 *   zero or negative          zero is not a payment and negative is a
 *                             refund, which is a different operation with
 *                             its own record. No refund policy is approved,
 *                             so none is invented here.
 *   more than is outstanding  over-collection has no approved treatment
 *                             either. Refused rather than stored as a
 *                             liability nobody has defined.
 *   a driver receipt with no driver
 *
 * Two kinds of repeat, and only one of them is wrong
 * -------------------------------------------------
 * Two equal instalments are two genuine payments and must both be recorded.
 * One modal submitted twice is one payment recorded twice. They are
 * indistinguishable by amount, so they are told apart by an idempotency key
 * the caller supplies: a repeat of the same key returns the payment already
 * recorded instead of adding another. Without a key, nothing is deduplicated
 * — deduplicating by amount would silently swallow a real instalment.
 *
 * Concurrency: the booking row is locked for the whole transaction, so two
 * administrators collecting the last of a balance at the same moment cannot
 * both pass the outstanding check.
 */
class RecordJourneyCustomerCollection
{
    /**
     * @param  array{
     *     amount?: numeric-string|float|int|null,
     *     received_by?: CollectionRecipient|string|null,
     *     driver_id?: int|null,
     *     collected_at?: string|CarbonInterface|null,
     *     payment_reference?: string|null,
     *     idempotency_key?: string|null,
     *     notes?: string|null,
     * }  $data
     */
    public function handle(JourneyBooking $booking, Admin $admin, array $data = []): JourneyCustomerCollection
    {
        if (! $admin->can('create', JourneyCustomerCollection::class)) {
            throw JourneyFinanceException::unauthorized();
        }

        return DB::transaction(function () use ($booking, $admin, $data): JourneyCustomerCollection {
            // Locks the booking for the rest of the transaction: the
            // outstanding balance is read and acted on below, and two
            // concurrent collections must not both see the same balance.
            $booking->refreshForUpdate();

            $existing = $this->alreadyRecorded($data['idempotency_key'] ?? null);

            if ($existing !== null) {
                return $existing;
            }

            if ($booking->status === JourneyBookingStatus::Cancelled) {
                throw JourneyFinanceException::collectionOnCancelledBooking();
            }

            // The agreed price if one has been agreed, the backend's own
            // quote until then — so a deposit can be taken before the final
            // price is settled. A journey with no price at all ("price on
            // request") has nothing to check against.
            if ($booking->final_price_amount === null && $booking->original_price_amount === null) {
                throw JourneyFinanceException::collectionNeedsAgreedPrice();
            }

            $booking->load('customerCollections');
            $outstanding = $booking->outstandingCustomerAmount();

            // Omitted means "the rest of it", which is the common case and
            // the one an administrator would otherwise type by hand from a
            // figure on the screen.
            $amount = Money::parse($data['amount'] ?? null) ?? $outstanding;

            if (! Money::isPositive($amount)) {
                throw JourneyFinanceException::collectionMustBePositive();
            }

            if (Money::compare($amount, $outstanding) > 0) {
                throw JourneyFinanceException::collectionExceedsOutstanding(
                    Money::formatWithCurrency($outstanding),
                    Money::formatWithCurrency($amount),
                );
            }

            $recipient = $this->recipientFrom($data['received_by'] ?? null);
            $driver = $recipient->createsDriverCustody()
                ? $this->resolveDriver($booking, $data['driver_id'] ?? null)
                : null;

            $collectedAt = filled($data['collected_at'] ?? null)
                ? Carbon::parse($data['collected_at'])->setTimezone(config('app.timezone'))
                : now();

            try {
                $collection = JourneyCustomerCollection::query()->create([
                    'journey_booking_id' => $booking->getKey(),
                    'received_by' => $recipient,
                    'driver_id' => $driver?->getKey(),
                    'amount' => $amount,
                    // Always USD: the customer's agreement is in dollars,
                    // and so is what they hand over. The provider side of
                    // this operation is EGP and is never mixed in here.
                    'currency' => Money::CURRENCY,
                    'collected_at' => $collectedAt,
                    'payment_reference' => $data['payment_reference'] ?? null,
                    'idempotency_key' => $data['idempotency_key'] ?? null,
                    'recorded_by_admin_id' => $admin->getKey(),
                    'notes' => $data['notes'] ?? null,
                ]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent submission of the same key got there first.
                // The unique index is the authority, not the read above.
                $duplicate = $this->alreadyRecorded($data['idempotency_key'] ?? null);

                if ($duplicate === null) {
                    throw JourneyFinanceException::collectionAlreadyRecorded();
                }

                return $duplicate;
            }

            activity('journeys')
                ->performedOn($collection)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $booking->reference,
                    'journey_booking_id' => $booking->getKey(),
                    'received_by' => $recipient->value,
                    'driver_id' => $driver?->getKey(),
                    'amount' => $amount,
                    'currency' => Money::CURRENCY,
                    'collected_at' => $collectedAt->toDateTimeString(),
                    // The position after this payment, so the trail shows
                    // what the booking's account looked like at the time
                    // rather than only the one movement.
                    'collected_total' => Money::add($booking->collectedAmount(), $amount),
                    'outstanding_after' => Money::subtract($outstanding, $amount),
                ])
                ->log('journey_collection.recorded');

            // The balance was read off this instance above, so its loaded
            // series is now one payment out of date. Left stale, the very
            // caller that recorded the payment would be told the booking
            // still owes the whole fare.
            $booking->load('customerCollections');

            return $collection;
        });
    }

    /**
     * The payment this key already recorded, if any.
     *
     * Null when no key was supplied: without one there is nothing to
     * deduplicate by, and guessing from the amount would swallow a genuine
     * second instalment of the same size.
     */
    private function alreadyRecorded(?string $idempotencyKey): ?JourneyCustomerCollection
    {
        if (! filled($idempotencyKey)) {
            return null;
        }

        return JourneyCustomerCollection::query()
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    private function recipientFrom(CollectionRecipient|string|null $given): CollectionRecipient
    {
        if ($given instanceof CollectionRecipient) {
            return $given;
        }

        // Company by default: see the note on this class. A wrong default
        // here must fail towards no obligation rather than towards a
        // fabricated one.
        return filled($given)
            ? CollectionRecipient::from($given)
            : CollectionRecipient::Company;
    }

    /**
     * The driver whose custody this cash enters.
     *
     * An explicit driver wins, because the office may be recording a
     * payment somebody else collected days ago. Otherwise it is the driver
     * on the operation: the one frozen at completion if it has run, else the
     * one currently assigned. Either way the id is frozen onto the row and
     * never read back through the departure.
     *
     * Trashed drivers are included: a driver who has since left still held
     * the money, and refusing to record it would lose the liability.
     */
    private function resolveDriver(JourneyBooking $booking, ?int $explicitDriverId): Driver
    {
        $departure = $booking->departure;
        $driverId = $explicitDriverId
            ?? $departure?->completed_driver_id
            ?? $departure?->driver_id;

        if ($driverId === null) {
            throw JourneyFinanceException::driverCollectionNeedsRecipient();
        }

        return Driver::withTrashed()->findOrFail($driverId);
    }
}
