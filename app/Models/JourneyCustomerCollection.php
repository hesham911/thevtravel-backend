<?php

namespace App\Models;

use App\Models\Concerns\LocksDriverLedgerEntry;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The record that a driver took a journey's price from the customer in cash.
 *
 * The only evidence in the system that a journey customer has paid. Append
 * only: nothing here is edited or deleted, because the row is what says a
 * particular driver is holding a particular amount of the company's money.
 *
 * `driver_id` is frozen at the moment of recording and is never read through
 * the booking: reassigning a booking afterwards must not move someone else's
 * cash liability onto a driver who never held it.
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
        'driver_id',
        'amount',
        'currency',
        'collected_at',
        'recorded_by_admin_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'collected_at' => 'datetime',
            'amount' => 'decimal:2',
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
}
