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
 * Records commission the company has paid to a driver.
 *
 * Reduces the driver payable and nothing else. It is NOT a handover and does
 * not touch what the driver owes: a driver can be paid their commission in
 * full and still be holding a month of collected fares.
 *
 * Capped at the outstanding payable, under a row lock. Paying more than is
 * owed would drive the balance negative, which here would mean the driver
 * owes the company commission — not a thing that exists. Partial payments
 * are ordinary and supported by the cap itself, and a payment is entirely
 * independent of any cash receipt: either can happen without the other.
 *
 * The same idempotency key the handover ledger uses, for the same reason: a
 * resubmitted form pays once.
 *
 * How the money reached the driver is outside this system. This is the
 * record that it did, with the amount, the moment, the administrator and a
 * reference.
 */
class RecordDriverCommissionPayment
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

                $outstanding = $this->ledger->balances($locked)->driverPayable;

                if (Money::greaterThan($amount, $outstanding)) {
                    throw TransportationFinanceException::commissionPaymentExceedsPayable(
                        Money::formatWithCurrency($outstanding)
                    );
                }

                return DriverSettlementEntry::query()->create([
                    'driver_id' => $locked->getKey(),
                    'entry_type' => SettlementEntryType::CommissionPayment,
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
            ->log('driver_settlement.commission_paid');

        if ($statement !== null) {
            app(RefreshDriverStatementStatus::class)->handle($statement);
        }

        return $entry;
    }
}
