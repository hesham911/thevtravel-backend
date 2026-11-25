<?php

namespace App\Models;

use App\Enums\Transportation\CashHandoverEntryType;
use App\Models\Concerns\LocksDriverLedgerEntry;
use Database\Factories\DriverCashHandoverFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One entry in the cash-handover ledger: money the company received from a
 * driver, or the reversal of an entry that should not have been posted.
 *
 * Never a commission payment. A handover only reduces what the driver owes
 * the company; what the company owes the driver is settled through
 * DriverSettlementEntry.
 *
 * Immutable once posted — nothing in the module updates or deletes a row
 * here. A mistake is corrected by a reversal, which leaves both the error
 * and the correction on the record.
 */
class DriverCashHandover extends Model
{
    /** @use HasFactory<DriverCashHandoverFactory> */
    use HasFactory;

    use LocksDriverLedgerEntry;

    protected $fillable = [
        'driver_id',
        'entry_type',
        'amount_usd',
        'currency',
        'handed_over_at',
        'received_by_admin_id',
        'reverses_handover_id',
        'driver_monthly_statement_id',
        'reference',
        'idempotency_key',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'entry_type' => CashHandoverEntryType::class,
            'amount_usd' => 'decimal:2',
            'handed_over_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<Admin, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'received_by_admin_id');
    }

    /** The handover this row reverses, when it is a reversal. */
    /** @return BelongsTo<DriverCashHandover, $this> */
    public function reversedHandover(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_handover_id');
    }

    /**
     * The reversal posted against this handover, if any. hasOne rather than
     * hasMany: `reverses_handover_id` is unique, so there can only be one.
     *
     * @return HasOne<DriverCashHandover, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_handover_id');
    }

    /** @return BelongsTo<DriverMonthlyStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(DriverMonthlyStatement::class, 'driver_monthly_statement_id');
    }

    public function isReversal(): bool
    {
        return $this->entry_type === CashHandoverEntryType::Reversal;
    }

    /** Whether this handover has already been reversed and so cannot be again. */
    public function isReversed(): bool
    {
        return $this->reversal()->exists();
    }

    public function canBeReversed(): bool
    {
        return ! $this->isReversal() && ! $this->isReversed();
    }
}
