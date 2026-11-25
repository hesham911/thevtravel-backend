<?php

namespace App\Models;

use App\Enums\Transportation\RefundFundingSource;
use App\Models\Concerns\LocksDriverLedgerEntry;
use Database\Factories\TransportationCollectionRefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money given back to a customer after their fare had already been
 * collected.
 *
 * Append-only, and purely a record: refund processing happens outside this
 * system and nothing here initiates one.
 *
 * `funded_by` is what the balance calculation reads. Only a driver-funded
 * refund reduces the company receivable — if the company refunded the
 * customer itself, the driver is still holding the collected cash and still
 * owes it.
 */
class TransportationCollectionRefund extends Model
{
    /** @use HasFactory<TransportationCollectionRefundFactory> */
    use HasFactory;

    use LocksDriverLedgerEntry;

    protected $fillable = [
        'transportation_customer_collection_id',
        'driver_id',
        'amount_usd',
        'currency',
        'funded_by',
        'refunded_at',
        'recorded_by_admin_id',
        'reference',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'amount_usd' => 'decimal:2',
            'funded_by' => RefundFundingSource::class,
            'refunded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TransportationCustomerCollection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(TransportationCustomerCollection::class, 'transportation_customer_collection_id');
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
}
