<?php

namespace App\Models;

use App\Enums\Transportation\DriverStatementStatus;
use Carbon\CarbonInterface;
use Database\Factories\DriverMonthlyStatementFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One driver's financial month — the period an administrator reviews and
 * settles.
 *
 * Holds no figures. Every number on a statement is derived from the ledger
 * at read time by App\Services\Transportation\DriverLedger; storing totals
 * here would create a second version of the truth that a later correction
 * could contradict.
 *
 * The month's boundaries are computed in the application timezone, the same
 * one the lifecycle timestamps are stored in, so "October activity" means
 * the same thing here as it does on a booking.
 *
 * `closed_at` is the lock. While it is set, no new entry may be attributed
 * to this period — and closing says nothing about whether the period was
 * paid (see DriverStatementStatus).
 */
class DriverMonthlyStatement extends Model
{
    /** @use HasFactory<DriverMonthlyStatementFactory> */
    use HasFactory;

    protected $fillable = [
        'driver_id',
        'year',
        'month',
        'status',
        'closed_at',
        'closed_by_admin_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'status' => DriverStatementStatus::class,
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** @return BelongsTo<Admin, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'closed_by_admin_id');
    }

    /** Handovers and settlement receipts posted during this period's review. */
    /** @return HasMany<DriverCashHandover, $this> */
    public function handovers(): HasMany
    {
        return $this->hasMany(DriverCashHandover::class, 'driver_monthly_statement_id');
    }

    /** @return HasMany<DriverSettlementEntry, $this> */
    public function settlementEntries(): HasMany
    {
        return $this->hasMany(DriverSettlementEntry::class, 'driver_monthly_statement_id');
    }

    /**
     * Finds or creates the statement for a driver and period.
     *
     * firstOrCreate against the unique (driver, year, month) index, so two
     * administrators opening the same month at the same moment land on the
     * same row rather than creating two.
     */
    public static function forPeriod(Driver $driver, int $year, int $month): self
    {
        return static::query()->firstOrCreate(
            [
                'driver_id' => $driver->getKey(),
                'year' => $year,
                'month' => $month,
            ],
            ['status' => DriverStatementStatus::Open],
        );
    }

    /** The first instant of this period, in application time. */
    public function periodStart(): CarbonInterface
    {
        return Carbon::create($this->year, $this->month, 1, 0, 0, 0, config('app.timezone'));
    }

    /** The last instant of this period, in application time. */
    public function periodEnd(): CarbonInterface
    {
        return $this->periodStart()->endOfMonth();
    }

    public function periodLabel(): string
    {
        return $this->periodStart()->translatedFormat('F Y');
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function acceptsPostings(): bool
    {
        return ! $this->isClosed();
    }
}
