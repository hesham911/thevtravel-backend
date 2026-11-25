<?php

namespace App\Models;

use App\Enums\Transportation\SettlementEntryType;
use App\Models\Concerns\LocksDriverLedgerEntry;
use Database\Factories\DriverSettlementEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One entry in the settlement ledger: an offset between the driver's two
 * balances, a commission payment made to them, or the reversal of either.
 *
 * Cash received from a driver is not here — that is a handover, so the
 * company receivable has exactly one reducer and cannot go down twice for
 * the same money.
 *
 * Immutable once posted. Corrections are reversals, which is also how a
 * mistake in an already-closed period is put right without touching that
 * period's own entries.
 */
class DriverSettlementEntry extends Model
{
    /** @use HasFactory<DriverSettlementEntryFactory> */
    use HasFactory;

    use LocksDriverLedgerEntry;

    protected $fillable = [
        'driver_id',
        'entry_type',
        'amount_usd',
        'currency',
        'settled_at',
        'recorded_by_admin_id',
        'reverses_entry_id',
        'driver_monthly_statement_id',
        'reference',
        'idempotency_key',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'entry_type' => SettlementEntryType::class,
            'amount_usd' => 'decimal:2',
            'settled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<Admin, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'recorded_by_admin_id');
    }

    /** @return BelongsTo<DriverSettlementEntry, $this> */
    public function reversedEntry(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_entry_id');
    }

    /** @return HasOne<DriverSettlementEntry, $this> */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id');
    }

    /** @return BelongsTo<DriverMonthlyStatement, $this> */
    public function statement(): BelongsTo
    {
        return $this->belongsTo(DriverMonthlyStatement::class, 'driver_monthly_statement_id');
    }

    public function isReversed(): bool
    {
        return $this->reversal()->exists();
    }

    public function canBeReversed(): bool
    {
        return $this->entry_type->reversalType() !== null && ! $this->isReversed();
    }
}
