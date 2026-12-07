<?php

namespace App\Models;

use App\Enums\Journeys\CollectionRecipient;
use App\Models\Concerns\LocksDriverLedgerEntry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One payment received against a journey booking.
 *
 * The only evidence in the system that a journey customer has paid anything.
 * Append only: nothing here is edited or deleted, because the row is what
 * says a particular amount of the company's money arrived, and from whom.
 *
 * One of many. A customer may leave a deposit and settle the balance later,
 * so a booking's paid-up position is the sum of its collections rather than
 * a figure stored beside them.
 *
 * `received_by` is the financial fact that decides whether this payment
 * creates a driver custody at all. Money paid into the office is revenue and
 * nothing else; money handed to a driver is the company's cash in somebody
 * else's pocket. Only the latter reaches the driver ledger, which is why
 * `driver_id` is nullable here — a deposit taken over the phone has no
 * driver, and inventing one would invent a debt.
 *
 * When there is a driver, it is frozen at the moment of recording and never
 * read back through the booking: reassigning a departure afterwards must not
 * move one driver's cash liability onto another who never held the money.
 */
class JourneyCustomerCollection extends Model
{
    use HasFactory;
    use LocksDriverLedgerEntry;

    /**
     * Written only by RecordJourneyCustomerCollection. Nothing is fillable
     * from a request: there is no public endpoint that records money.
     */
    protected $fillable = [
        'journey_booking_id',
        'received_by',
        'driver_id',
        'amount',
        'currency',
        'collected_at',
        'payment_reference',
        'idempotency_key',
        'recorded_by_admin_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime',
            'amount' => 'decimal:2',
            'received_by' => CollectionRecipient::class,
        ];
    }

    /** @return BelongsTo<JourneyBooking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(JourneyBooking::class, 'journey_booking_id');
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

    /** Whether this payment put the company's cash in a driver's hands. */
    public function isHeldByDriver(): bool
    {
        return $this->received_by === CollectionRecipient::Driver && $this->driver_id !== null;
    }

    /**
     * Payments a driver is actually holding — the only ones that belong on a
     * driver's balance.
     *
     * Both conditions are stated: the recipient says whose money this is,
     * and a driver id without the recipient (or the reverse) would be a row
     * the ledger cannot interpret, so neither alone is trusted.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeHeldByDriver(Builder $query): Builder
    {
        return $query->where('received_by', CollectionRecipient::Driver->value)
            ->whereNotNull('driver_id');
    }
}
