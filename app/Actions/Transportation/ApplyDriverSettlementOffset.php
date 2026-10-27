<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\SettlementEntryType;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Services\Transportation\DriverLedger;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sets a driver's two balances against each other.
 *
 * The driver is holding cash that belongs to the company, and the company
 * owes the driver commission they have earned. Rather than money moving in
 * both directions, the overlap is cancelled: one offset reduces the company
 * receivable AND the driver payable by the same amount, exactly once each.
 *
 * That is why an offset is a recorded entry and not something inferred from
 * the difference between the balances. Inferring it would make the two
 * balances indistinguishable from a single net figure, and a net figure
 * cannot answer "how much cash is this driver still holding" — which is the
 * question an audit asks.
 *
 * The offset is capped at the SMALLER of the two balances. Anything larger
 * would push one of them negative, which is not a discount or a credit but
 * an error: it would say the company owes a driver money it never took, or
 * that a driver has handed over cash they never collected. Partial offsets
 * are normal and need no special handling — the cap is simply the headroom
 * at the time.
 *
 * Never automatic. Opening or closing a statement applies nothing; an
 * administrator decides to offset and says how much, because the decision is
 * theirs and the entry has to name them.
 *
 * Both the headroom check and the insert happen with the driver's row
 * locked, so two administrators offsetting at the same moment cannot
 * between them exceed either balance. The whole posting is one transaction:
 * if anything fails, no entry exists and the statement's status is untouched.
 */
class ApplyDriverSettlementOffset
{
    public function __construct(private readonly DriverLedger $ledger) {}

    /**
     * @param  array{amount_usd?: numeric-string|float|int|null, settled_at?: string|CarbonInterface|null, reference?: string|null, notes?: string|null, idempotency_key?: string|null}  $data
     */
    public function handle(
        Driver $driver,
        Admin $admin,
        array $data,
        ?DriverMonthlyStatement $statement = null,
    ): DriverSettlementEntry {
        if (! $admin->can('create', DriverSettlementEntry::class)) {
            throw TransportationFinanceException::unauthorized();
        }

        if ($statement !== null && $statement->isClosed()) {
            throw TransportationFinanceException::statementClosed($statement->periodLabel());
        }

        $amount = Money::parse($data['amount_usd'] ?? null);

        if ($amount === null || ! Money::isPositive($amount)) {
            throw TransportationFinanceException::amountMustBePositive();
        }

        $settledAt = isset($data['settled_at']) && filled($data['settled_at'])
            ? Carbon::parse($data['settled_at'])->setTimezone(config('app.timezone'))
            : now();

        try {
            $entry = DB::transaction(function () use ($driver, $admin, $amount, $settledAt, $statement, $data): DriverSettlementEntry {
                $locked = Driver::withTrashed()
                    ->whereKey($driver->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                $balances = $this->ledger->balances($locked);
                $available = $balances->offsettableAmount();

                if (Money::greaterThan($amount, $available)) {
                    throw TransportationFinanceException::offsetExceedsAvailable(
                        Money::formatWithCurrency($available)
                    );
                }

                return DriverSettlementEntry::query()->create([
                    'driver_id' => $locked->getKey(),
                    'entry_type' => SettlementEntryType::Offset,
                    'amount_usd' => $amount,
                    'currency' => 'USD',
                    'settled_at' => $settledAt,
                    'recorded_by_admin_id' => $admin->getKey(),
                    'driver_monthly_statement_id' => $statement?->getKey(),
                    'reference' => $data['reference'] ?? null,
                    'idempotency_key' => $data['idempotency_key'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw TransportationFinanceException::duplicatePosting();
        }

        activity('transportation')
            ->performedOn($entry)
            ->causedBy($admin)
            ->withProperties([
                'driver_id' => $driver->getKey(),
                'amount_usd' => $amount,
                'settled_at' => $settledAt->toDateTimeString(),
                'driver_monthly_statement_id' => $statement?->getKey(),
            ])
            ->log('driver_settlement.offset_applied');

        if ($statement !== null) {
            app(RefreshDriverStatementStatus::class)->handle($statement);
        }

        return $entry;
    }
}
