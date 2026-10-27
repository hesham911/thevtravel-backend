<?php

namespace App\Enums\Transportation;

/**
 * Where a driver's financial month stands.
 *
 * Precise semantics matter here more than anywhere else in the module,
 * because three of these four states are routinely confused in practice:
 *
 *   Open              activity may still be posted into the period.
 *   PartiallySettled  settlement activity has happened and at least one
 *                     balance is still outstanding.
 *   Settled           both balances are zero. The money is done.
 *   Closed            an administrator has locked the period. This says
 *                     nothing about whether it was paid — a period can be
 *                     closed with money outstanding in either direction, and
 *                     no further entry may be attributed to it afterwards.
 *
 * Settled and Closed are independent facts, which is why closing never
 * implies payment and settling never implies a lock.
 */
enum DriverStatementStatus: string
{
    case Open = 'open';
    case PartiallySettled = 'partially_settled';
    case Settled = 'settled';
    case Closed = 'closed';

    public function label(): string
    {
        return __('admin.transportation_finance.statement_status_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::PartiallySettled => 'info',
            self::Settled => 'success',
            self::Closed => 'gray',
        };
    }
}
