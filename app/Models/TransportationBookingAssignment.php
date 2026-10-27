<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a booking's driver-assignment history: who was driving
 * before, who is driving now, which administrator changed it and when.
 *
 * Append-only. Nothing in the module updates or deletes a row, which is what
 * lets the trail be read as evidence long after the booking was settled.
 */
class TransportationBookingAssignment extends Model
{
    protected $fillable = [
        'transportation_booking_id',
        'previous_driver_id',
        'new_driver_id',
        'assigned_by_admin_id',
    ];

    /** @return BelongsTo<TransportationBooking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(TransportationBooking::class, 'transportation_booking_id');
    }

    /** @return BelongsTo<Driver, $this> */
    public function previousDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'previous_driver_id');
    }

    /** @return BelongsTo<Driver, $this> */
    public function newDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'new_driver_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_by_admin_id');
    }
}
