<?php

namespace App\Actions\Transportation;

use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\DriverSettlementEntry;
use App\Support\Transportation\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Undoes an offset or a commission payment that should not have been posted.
 *
 * A correction, never a deletion — the mistaken entry stays and this one
 * sits beside it, so the trail shows both what was done and what was done
 * about it. This is also the mechanism for correcting a period that has
 * already been closed: the reversal is dated now and belongs to the current
 * period, so the locked month's own entries are never touched.
 *
 * An offset's reversal gives BOTH balances back, exactly as the offset took
 * both away. A commission payment's reversal gives back only the payable,
 * exactly as the payment reduced only the payable. Each is derived from the
 * entry's own type rather than chosen by the caller, so a reversal can never
 * discharge a different obligation from the one it is undoing.
 *
 * One reversal per entry, guaranteed by the unique index on
 * `reverses_entry_id`. A reversal cannot itself be reversed: it has no
 * reversal type, and re-posting the original is the honest way to redo it.
 */
class ReverseDriverSettlementEntry
{
    public function handle(DriverSettlementEntry $entry, Admin $admin, ?string $reason = null): DriverSettlementEntry
    {
        if (! $admin->can('reverse', $entry)) {
            throw TransportationFinanceException::unauthorized();
        }

        $reversalType = $entry->entry_type->reversalType();

        if ($reversalType === null) {
            throw TransportationFinanceException::entryAlreadyReversed();
        }

        if ($entry->isReversed()) {
            throw TransportationFinanceException::entryAlreadyReversed();
        }

        try {
            $reversal = DB::transaction(function () use ($entry, $admin, $reversalType, $reason): DriverSettlementEntry {
                $locked = DriverSettlementEntry::query()
                    ->whereKey($entry->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->isReversed()) {
                    throw TransportationFinanceException::entryAlreadyReversed();
                }

                return DriverSettlementEntry::query()->create([
                    'driver_id' => $locked->driver_id,
                    'entry_type' => $reversalType,
                    'amount_usd' => Money::of($locked->amount_usd),
                    'currency' => 'USD',
                    'settled_at' => now(),
                    'recorded_by_admin_id' => $admin->getKey(),
                    'reverses_entry_id' => $locked->getKey(),
                    'reference' => $locked->reference,
                    'notes' => $reason,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw TransportationFinanceException::entryAlreadyReversed();
        }

        activity('transportation')
            ->performedOn($reversal)
            ->causedBy($admin)
            ->withProperties([
                'driver_id' => $entry->driver_id,
                'reverses_entry_id' => $entry->getKey(),
                'reversed_type' => $entry->entry_type->value,
                'amount_usd' => Money::of($entry->amount_usd),
                'reason' => $reason,
            ])
            ->log('driver_settlement.entry_reversed');

        // The statement the original belonged to is re-read rather than the
        // reversal's own (which has none): its figures have changed.
        if ($entry->driver_monthly_statement_id !== null && $entry->statement !== null) {
            app(RefreshDriverStatementStatus::class)->handle($entry->statement);
        }

        return $reversal;
    }
}
