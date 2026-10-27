<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\CashHandoverEntryType;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Services\Transportation\DriverLedger;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records cash the company has physically received from a driver.
 *
 * Never a commission payment. A handover only reduces what the driver owes
 * the company; what the company owes the driver is paid through
 * RecordDriverCommissionPayment. Treating one as the other is the mistake
 * this whole module is arranged to prevent.
 *
 * Not tied to a booking, on purpose. A driver hands over a bundle of cash
 * covering several trips in an amount that does not line up with individual
 * fares, so forcing an allocation would mean inventing one. Many handovers
 * per driver and partial handovers are both normal and need no special case.
 *
 * A handover may not exceed what the driver actually owes. The check is made
 * inside the transaction with the driver's row locked, so two administrators
 * taking cash at the same counter cannot each see the full outstanding
 * balance and between them hand over more than the driver was holding —
 * which would leave the company owing a driver money it never took.
 *
 * `idempotencyKey` is how a double-clicked button or a replayed request
 * posts once: the key is unique in the database, and the second insert is
 * refused there rather than relying on a check that a race could pass. The
 * caller sends one key per submitted form.
 *
 * `statement` is set when the handover is posted during a monthly review, so
 * the settlement screen's "cash received from the driver" lands in this
 * ledger and not in a second one — the company receivable keeps exactly one
 * reducer. A closed statement refuses the posting: a locked period is not
 * modified silently.
 */
class RecordDriverCashHandover
{
    public function __construct(private readonly DriverLedger $ledger) {}

    /**
     * @param  array{amount_usd?: numeric-string|float|int|null, handed_over_at?: string|CarbonInterface|null, reference?: string|null, notes?: string|null, idempotency_key?: string|null}  $data
     */
    public function handle(
        Driver $driver,
        Admin $admin,
        array $data,
        ?DriverMonthlyStatement $statement = null,
    ): DriverCashHandover {
        if (! $admin->can('create', DriverCashHandover::class)) {
            throw TransportationFinanceException::unauthorized();
        }

        if ($statement !== null && $statement->isClosed()) {
            throw TransportationFinanceException::statementClosed($statement->periodLabel());
        }

        $amount = Money::parse($data['amount_usd'] ?? null);

        if ($amount === null || ! Money::isPositive($amount)) {
            throw TransportationFinanceException::amountMustBePositive();
        }

        $handedOverAt = isset($data['handed_over_at']) && filled($data['handed_over_at'])
            ? Carbon::parse($data['handed_over_at'])->setTimezone(config('app.timezone'))
            : now();

        try {
            $handover = DB::transaction(function () use ($driver, $admin, $amount, $handedOverAt, $statement, $data): DriverCashHandover {
                // Locking the driver row serializes every balance-changing
                // posting for this driver, which is what makes the headroom
                // check below safe. The row itself is not modified — it is
                // the module's agreed lock for "this driver's account".
                $locked = Driver::withTrashed()
                    ->whereKey($driver->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $outstanding = $this->ledger->balances($locked)->companyReceivable;

                if (Money::greaterThan($amount, $outstanding)) {
                    throw TransportationFinanceException::handoverExceedsReceivable(
                        Money::formatWithCurrency($outstanding)
                    );
                }

                return DriverCashHandover::query()->create([
                    'driver_id' => $locked->getKey(),
                    'entry_type' => CashHandoverEntryType::Handover,
                    'amount_usd' => $amount,
                    'currency' => 'USD',
                    'handed_over_at' => $handedOverAt,
                    'received_by_admin_id' => $admin->getKey(),
                    'driver_monthly_statement_id' => $statement?->getKey(),
                    'reference' => $data['reference'] ?? null,
                    'idempotency_key' => $data['idempotency_key'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // The idempotency key is already in the ledger: this exact
            // submission has been posted, so nothing is posted again.
            throw TransportationFinanceException::duplicatePosting();
        }

        activity('transportation')
            ->performedOn($handover)
            ->causedBy($admin)
            ->withProperties([
                'driver_id' => $driver->getKey(),
                'amount_usd' => $amount,
                'handed_over_at' => $handedOverAt->toDateTimeString(),
                'driver_monthly_statement_id' => $statement?->getKey(),
                'reference' => $data['reference'] ?? null,
            ])
            ->log('driver_cash_handover.recorded');

        if ($statement !== null) {
            app(RefreshDriverStatementStatus::class)->handle($statement);
        }

        return $handover;
    }
}
