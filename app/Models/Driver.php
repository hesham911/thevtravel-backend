<?php

namespace App\Models;

use Database\Factories\DriverFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A driver and the single car they drive.
 *
 * Managed only from the dashboard — there is no driver authentication, no
 * driver-facing API and no self-service here. `is_active` is the dispatch
 * switch: an inactive driver stays on every booking they have already run
 * (history must not change) but can no longer be assigned to a new one or
 * used to complete a trip.
 *
 * @property-read string $vehicle_summary
 */
class Driver extends Model
{
    /** @use HasFactory<DriverFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'phone_number',
        'whatsapp_number',
        'car_type',
        'car_make_model',
        'license_plate',
        'passenger_capacity',
        'luggage_capacity',
        'is_active',
        'internal_notes',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'passenger_capacity' => 'integer',
            'luggage_capacity' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<TransportationBooking, $this> */
    public function bookings(): HasMany
    {
        return $this->hasMany(TransportationBooking::class);
    }

    /**
     * Trips still ahead of this driver, soonest first — the dispatcher's
     * "what is this driver doing next" list.
     *
     * @return HasMany<TransportationBooking, $this>
     */
    public function upcomingBookings(): HasMany
    {
        return $this->bookings()
            ->where('pickup_at', '>=', now())
            ->orderBy('pickup_at');
    }

    /**
     * Trips already behind them, most recent first.
     *
     * @return HasMany<TransportationBooking, $this>
     */
    public function previousBookings(): HasMany
    {
        return $this->bookings()
            ->where('pickup_at', '<', now())
            ->orderByDesc('pickup_at');
    }

    /**
     * Trips this driver was the one who actually ran. Separate from
     * bookings(): a reassignment moves `driver_id` away, but the driver who
     * completed a trip is frozen on it and is the one a future settlement
     * owes.
     *
     * @return HasMany<TransportationBooking, $this>
     */
    public function completedBookings(): HasMany
    {
        return $this->hasMany(TransportationBooking::class, 'completed_driver_id');
    }

    /** @return HasMany<TransportationBookingAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(TransportationBookingAssignment::class, 'new_driver_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    /**
     * The dashboard's administrative trail for this driver, newest first.
     *
     * The related class is whatever `activitylog.activity_model` is
     * configured to, so Model is the most it can be typed as here.
     *
     * @return MorphMany<Model, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(config('activitylog.activity_model'), 'subject')
            ->latest();
    }

    /** @param  Builder<Driver>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Whether this driver may be put on a booking at all. Kept on the model
     * so the Filament select, the assignment action and the completion action
     * all answer the question the same way.
     */
    public function isAssignable(): bool
    {
        return $this->is_active && $this->deleted_at === null;
    }

    /** Whether the whole party fits in this driver's car. */
    public function canCarry(int $passengers): bool
    {
        return $passengers <= $this->passenger_capacity;
    }

    /** One line naming the car, for a select option or a table column. */
    public function getVehicleSummaryAttribute(): string
    {
        return trim("{$this->car_make_model} ({$this->car_type}) · {$this->license_plate}");
    }

    /**
     * Whether any booking has ever named this driver — including trips they
     * were reassigned off and trips they completed. A driver with history is
     * never deleted (see DriverPolicy::delete): deactivation is how a driver
     * stops being used.
     */
    public function hasBookingHistory(): bool
    {
        return $this->bookings()->withTrashed()->exists()
            || $this->completedBookings()->withTrashed()->exists()
            || $this->assignments()->exists();
    }
}
