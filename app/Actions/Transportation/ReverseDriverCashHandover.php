<?php

namespace App\Actions\Transportation;

use App\Enums\Transportation\CashHandoverEntryType;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\DriverCashHandover;
use App\Support\Transportation\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Undoes a handover that should not have been posted — the wrong driver, the
 * wrong amount, an entry made twice by hand.
 *
 * A correction, never a deletion. The mistaken handover stays in the ledger
 * and this entry sits beside it, so the record shows what was entered and
 * what was done about it. Editing or removing the original would leave the
 * books agreeing with themselves and agreeing with nothing else.
 *
 * The reversal is for the original's full amount: a handover either happened
 * or it did not. A genuinely smaller handover is the reversal plus a new
 * entry for the right figure, which reads correctly afterwards in a way a
 * silently adjusted amount never does.
 *
 * One reversal per handover, guaranteed by the unique index on
 * `reverses_handover_id` rather than by the check below alone — two
 * concurrent attempts would both pass a read-then-write check, and the
 * database refusal is translated into the same message.
 *
 * A reversal is dated now, not backdated to the original. The correction
 * happened today, and a statement for an earlier month must not change
 * retroactively because of it.
 */
class ReverseDriverCashHandover
{
    public function handle(DriverCashHandover $handover, Admin $admin, ?string $reason = null): DriverCashHandover
    {
        if (! $admin->can('reverse', $handover)) {
            throw TransportationFinanceException::unauthorized();
        }

        if ($handover->isReversal()) {
            throw TransportationFinanceException::cannotReverseAReversal();
        }

        if ($handover->isReversed()) {
            throw TransportationFinanceException::handoverAlreadyReversed();
        }

        try {
            $reversal = DB::transaction(function () use ($handover, $admin, $reason): DriverCashHandover {
                $locked = DriverCashHandover::query()
                    ->whereKey($handover->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->isReversed()) {
                    throw TransportationFinanceException::handoverAlreadyReversed();
                }

                return DriverCashHandover::query()->create([
                    'driver_id' => $locked->driver_id,
                    'entry_type' => CashHandoverEntryType::Reversal,
                    // Positive, like every stored amount. The balance
                    // subtracts reversals rather than adding a negative, so
                    // no query has to remember a sign convention.
                    'amount_usd' => Money::of($locked->amount_usd),
                    'currency' => 'USD',
                    'handed_over_at' => now(),
                    'received_by_admin_id' => $admin->getKey(),
                    'reverses_handover_id' => $locked->getKey(),
                    'reference' => $locked->reference,
                    'notes' => $reason,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw TransportationFinanceException::handoverAlreadyReversed();
        }

        activity('transportation')
            ->performedOn($reversal)
            ->causedBy($admin)
            ->withProperties([
                'driver_id' => $handover->driver_id,
                'reverses_handover_id' => $handover->getKey(),
                'amount_usd' => Money::of($handover->amount_usd),
                'reason' => $reason,
            ])
            ->log('driver_cash_handover.reversed');

        return $reversal;
    }
}
