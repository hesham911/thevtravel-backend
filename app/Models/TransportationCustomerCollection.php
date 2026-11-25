<?php

namespace App\Models;

use App\Enums\Transportation\RefundFundingSource;
use App\Models\Concerns\LocksDriverLedgerEntry;
use App\Support\Transportation\Money;
use Database\Factories\TransportationCustomerCollectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The record that a driver took the full fare from the customer in cash.
 *
 * The only evidence of a customer payment anywhere in the system. Written
 * once by RecordCustomerCollection and never updated or deleted: a
 * cancellation or a correction afterwards is a refund entry against it, so
 * the original liability stays on the books.
 *
 * `driver` is the driver who actually took the money, frozen at the moment
 * of recording. Reading the booking's current driver instead would let a
 * later reassignment move someone else's cash onto a driver who never held
 * it.
 *
 * @property-read string $outstanding_amount_usd
 */
class TransportationCustomerCollection extends Model
{
    /** @use HasFactory<TransportationCustomerCollectionFactory> */
    use HasFactory;

    use LocksDriverLedgerEntry;

    protected $fillable = [
        'transportation_booking_id',
        'driver_id',
        'amount_usd',
        'currency',
        'collected_at',
        'recorded_by_admin_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount_usd' => 'decimal:2',
            'collected_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TransportationBooking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(TransportationBooking::class, 'transportation_booking_id');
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

    /** @return HasMany<TransportationCollectionRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(TransportationCollectionRefund::class, 'transportation_customer_collection_id')
            ->orderBy('refunded_at');
    }

    /**
     * Refunds against this collection that the driver funded out of the cash
     * they were holding — the only ones that reduce what they owe the
     * company. A company-funded refund is recorded but does not appear here.
     */
    public function driverFundedRefundTotal(): string
    {
        return Money::of(
            $this->refunds()
                ->where('funded_by', RefundFundingSource::DriverCash->value)
                ->sum('amount_usd')
        );
    }

    /**
     * How much of this collection the driver is still holding on the
     * company's behalf, ignoring any handovers — a per-booking view, not a
     * balance. Clamped at zero so an over-refunded row never reads as
     * negative cash.
     */
    public function getOutstandingAmountUsdAttribute(): string
    {
        return Money::atLeastZero(
            Money::subtract($this->amount_usd, $this->driverFundedRefundTotal())
        );
    }

    public function hasRefunds(): bool
    {
        return $this->refunds()->exists();
    }
}
