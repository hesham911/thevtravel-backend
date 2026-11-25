<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\DriverStatementStatus;
use App\Models\DriverMonthlyStatement;
use App\Services\Transportation\DriverLedger;
use App\Services\Transportation\DriverPeriodLock;
use Illuminate\Support\Facades\DB;

/**
 * Re-derives a statement's status from the ledger after money has moved.
 *
 * The status is a reading of the figures, not an independent fact somebody
 * types, so it is recalculated rather than set — which is what stops a
 * statement claiming to be settled while the ledger says otherwise.
 *
 * The three derived states:
 *
 *   settled            both balances, cumulative to the end of this period,
 *                      are zero. Cumulative rather than month-only on
 *                      purpose: a month whose own activity nets to nothing
 *                      while an earlier balance is still outstanding is not
 *                      settled, and saying it was would lose the carry
 *                      forward.
 *   partially_settled  settlement activity has happened in this period and
 *                      something is still outstanding.
 *   open               nothing has been settled here yet.
 *
 * A CLOSED statement is left exactly as it is. Closing is an administrator's
 * decision about the period, and a later correction elsewhere in the ledger
 * must not quietly reopen or relabel it — which is also why closing never
 * means paid.
 */
class RefreshDriverStatementStatus
{
    public function __construct(private readonly DriverLedger $ledger) {}

    public function handle(DriverMonthlyStatement $statement): DriverMonthlyStatement
    {
        return DB::transaction(function () use ($statement): DriverMonthlyStatement {
            app(DriverPeriodLock::class)->lock($statement->driver_id);
            $statement->refreshForUpdate();
            if ($statement->isClosed()) {
                return $statement;
            }

            $driver = $statement->driver;
            $periodEnd = $statement->periodEnd();
            $balances = $this->ledger->balances($driver, asOf: $periodEnd);

            $status = match (true) {
                $balances->isFullySettled() => DriverStatementStatus::Settled,
                $this->hasSettlementActivity($statement) => DriverStatementStatus::PartiallySettled,
                default => DriverStatementStatus::Open,
            };

            if ($statement->status !== $status) {
                $statement->forceFill(['status' => $status])->save();
            }

            return $statement;
        });
    }

    /**
     * Whether anything has been settled against this period — either an
     * entry recorded during its review, or cash and settlement activity
     * dated inside the month itself. Both count: a handover made at the
     * counter mid-month is settlement activity even though no statement
     * screen was open at the time.
     */
    private function hasSettlementActivity(DriverMonthlyStatement $statement): bool
    {
        if ($statement->settlementEntries()->exists() || $statement->handovers()->exists()) {
            return true;
        }

        $driver = $statement->driver;
        $start = $statement->periodStart();
        $end = $statement->periodEnd();

        return $driver->cashHandovers()
            ->whereBetween('handed_over_at', [$start, $end])
            ->exists()
            || $driver->settlementEntries()
                ->whereBetween('settled_at', [$start, $end])
                ->exists();
    }
}
