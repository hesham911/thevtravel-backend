<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\RefundFundingSource;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records that money has been given back to a customer whose fare was
 * already collected — the minimum correction workflow a cancellation after
 * collection needs.
 *
 * The refund itself happens outside this system, by hand, and this action
 * never initiates one. What it stores is the administrative record that it
 * happened, so the collected cash does not quietly disappear from the books.
 *
 * The original collection is never edited or deleted. It stays exactly as it
 * was recorded and this entry sits against it, which is what keeps the
 * original liability visible and the trail readable: the cash was taken, and
 * then some of it went back.
 *
 * `funded_by` is the decision that matters:
 *
 *   driver_cash — the driver handed the customer back cash they were holding
 *                 for the company. That obligation really is extinguished,
 *                 so the company receivable goes down.
 *   company     — the company refunded the customer itself. The driver is
 *                 still holding the collected cash and still owes it, so the
 *                 receivable does NOT go down. Reducing it here as well
 *                 would discharge one obligation twice for a single refund,
 *                 and the driver would appear square while still holding the
 *                 money.
 *
 * Refunds cannot exceed what is left of the collection, counting refunds
 * already recorded against it — checked under a row lock, so two
 * administrators cannot each refund the full fare at the same moment.
 */
class RecordCollectionRefund
{
    /**
     * @param  array{amount_usd?: numeric-string|float|int|null, funded_by: RefundFundingSource|string, refunded_at?: string|CarbonInterface|null, reference?: string|null, notes?: string|null}  $data
     */
    public function handle(
        TransportationCustomerCollection $collection,
        Admin $admin,
        array $data,
    ): TransportationCollectionRefund {
        if (! $admin->can('refund', $collection)) {
            throw TransportationFinanceException::unauthorized();
        }

        $amount = Money::parse($data['amount_usd'] ?? null);

        if ($amount === null || ! Money::isPositive($amount)) {
            throw TransportationFinanceException::amountMustBePositive();
        }

        $fundedBy = $data['funded_by'] instanceof RefundFundingSource
            ? $data['funded_by']
            : RefundFundingSource::from((string) $data['funded_by']);

        $refundedAt = isset($data['refunded_at']) && filled($data['refunded_at'])
            ? Carbon::parse($data['refunded_at'])->setTimezone(config('app.timezone'))
            : now();

        return DB::transaction(function () use ($collection, $admin, $amount, $fundedBy, $refundedAt, $data): TransportationCollectionRefund {
            // Lock the collection row for the duration: the headroom check
            // below reads the refunds already posted against it, and without
            // the lock two concurrent refunds could each see the full fare
            // available.
            $locked = TransportationCustomerCollection::query()
                ->whereKey($collection->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $alreadyRefunded = Money::of($locked->refunds()->sum('amount_usd'));
            $available = Money::subtract($locked->amount_usd, $alreadyRefunded);

            if (Money::greaterThan($amount, $available)) {
                throw TransportationFinanceException::refundExceedsCollection(
                    Money::formatWithCurrency($available)
                );
            }

            $refund = TransportationCollectionRefund::query()->create([
                'transportation_customer_collection_id' => $locked->getKey(),
                // Copied from the collection, never from the booking's current
                // driver: the refund concerns the cash THIS driver took.
                'driver_id' => $locked->driver_id,
                'amount_usd' => $amount,
                'currency' => 'USD',
                'funded_by' => $fundedBy,
                'refunded_at' => $refundedAt,
                'recorded_by_admin_id' => $admin->getKey(),
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            activity('transportation')
                ->performedOn($refund)
                ->causedBy($admin)
                ->withProperties([
                    'transportation_customer_collection_id' => $locked->getKey(),
                    'driver_id' => $locked->driver_id,
                    'amount_usd' => $amount,
                    'funded_by' => $fundedBy->value,
                    'refunded_at' => $refundedAt->toDateTimeString(),
                ])
                ->log('transportation_collection.refunded');

            return $refund;
        });
    }
}
