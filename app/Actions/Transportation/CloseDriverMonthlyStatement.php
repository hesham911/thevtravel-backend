<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\DriverStatementStatus;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\DriverMonthlyStatement;
use App\Services\Transportation\DriverLedger;
use App\Services\Transportation\DriverPeriodLock;
use App\Support\Transportation\Money;
use Illuminate\Support\Facades\DB;

/**
 * Locks a driver's financial month.
 *
 * Closing means NO FURTHER ENTRY MAY BE ATTRIBUTED TO THIS PERIOD. It does
 * not mean the period was paid, and this action deliberately does not
 * require that it was: an administrator can close a month with cash still
 * outstanding in either direction, which is the normal case when a balance
 * carries forward. Nothing is offset, paid or written off here — closing
 * performs no financial operation at all.
 *
 * What the outstanding balances were at the moment of closing is written
 * into the activity trail, because "what did we think was owed when we
 * closed October" is the question a dispute six months later turns on.
 *
 * Once closed, the status stays whatever an administrator sees here and is
 * not re-derived by RefreshDriverStatementStatus, so a later correction
 * elsewhere in the ledger cannot quietly relabel a closed period.
 *
 * Corrections after closing do not reopen the month. They are posted as
 * reversals or new entries in the current period, which keeps the closed
 * month's own entries exactly as they were and leaves both the original and
 * the correction on the record.
 */
class CloseDriverMonthlyStatement
{
    public function __construct(private readonly DriverLedger $ledger) {}

    public function handle(DriverMonthlyStatement $statement, Admin $admin, ?string $notes = null): DriverMonthlyStatement
    {
        if (! $admin->can('close', $statement)) {
            throw TransportationFinanceException::unauthorized();
        }

        if ($statement->isClosed()) {
            throw TransportationFinanceException::statementAlreadyClosed($statement->periodLabel());
        }

        DB::transaction(function () use ($statement, $admin, $notes): void {
            app(DriverPeriodLock::class)->lock($statement->driver_id);

            $locked = DriverMonthlyStatement::query()
                ->whereKey($statement->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isClosed()) {
                throw TransportationFinanceException::statementAlreadyClosed($locked->periodLabel());
            }

            $statement->forceFill([
                'status' => DriverStatementStatus::Closed,
                'closed_at' => now(),
                'closed_by_admin_id' => $admin->getKey(),
                // array_key_exists semantics are not needed here: a close
                // either carries a note or does not, and there is no earlier
                // note on an open statement to preserve.
                'notes' => $notes ?? $locked->notes,
            ])->save();

            $balances = $this->ledger->balances($locked->driver, asOf: $locked->periodEnd());

            activity('transportation')
                ->performedOn($statement)
                ->causedBy($admin)
                ->withProperties([
                    'driver_id' => $statement->driver_id,
                    'year' => $statement->year,
                    'month' => $statement->month,
                    // Recorded as of the close, so the figures the administrator
                    // was looking at are preserved even though every number on a
                    // statement is otherwise derived.
                    'company_receivable_at_close' => $balances->companyReceivable,
                    'driver_payable_at_close' => $balances->driverPayable,
                    'net_settlement_at_close' => $balances->netSettlement(),
                    'fully_settled' => $balances->isFullySettled(),
                    'notes' => $notes,
                ])
                ->log('driver_statement.closed');

        });

        return $statement->refresh();
    }

    /**
     * Whether closing this period would leave money outstanding — used to
     * warn the administrator in the confirmation modal, never to refuse.
     */
    public function wouldLeaveOutstandingBalance(DriverMonthlyStatement $statement): bool
    {
        $balances = $this->ledger->balances($statement->driver, asOf: $statement->periodEnd());

        return ! Money::isZero($balances->companyReceivable)
            || ! Money::isZero($balances->driverPayable);
    }
}
