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

    /**
     * Journey departures this driver is expected to drive. A driver does both
     * kinds of work and has one account with the company for them (see
     * DriverLedger).
     *
     * The departure, not the booking: one van driven once is one piece of
     * work for this driver, however many customers are on board.
     *
     * @return HasMany<JourneyDeparture, $this>
     */
    public function journeyDepartures(): HasMany
    {
        return $this->hasMany(JourneyDeparture::class);
    }

    /**
     * Departures frozen onto this driver at completion — what they actually
     * drove, and therefore whose earnings they are.
     *
     * @return HasMany<JourneyDeparture, $this>
     */
    public function completedJourneyDepartures(): HasMany
    {
        return $this->hasMany(JourneyDeparture::class, 'completed_driver_id');
    }

    /**
     * Journey prices this driver collected from customers, newest first.
     * Append-only, exactly like the transfer collections beside them.
     *
     * @return HasMany<JourneyCustomerCollection, $this>
     */
    public function journeyCustomerCollections(): HasMany
    {
        return $this->hasMany(JourneyCustomerCollection::class)
            ->orderByDesc('collected_at');
    }

    /**
     * Fares this driver collected from customers, newest first.
     *
     * Append-only history: these rows are the evidence of company cash the
     * driver has held, so there is no cascade from the driver and nothing
     * here is ever edited away.
     *
     * @return HasMany<TransportationCustomerCollection, $this>
     */
    public function customerCollections(): HasMany
    {
        return $this->hasMany(TransportationCustomerCollection::class)
            ->orderByDesc('collected_at');
    }

    /** @return HasMany<TransportationCollectionRefund, $this> */
    public function collectionRefunds(): HasMany
    {
        return $this->hasMany(TransportationCollectionRefund::class)
            ->orderByDesc('refunded_at');
    }

    /**
     * The chronological cash-handover ledger for this driver — handovers and
     * the reversals that corrected them, newest first.
     *
     * @return HasMany<DriverCashHandover, $this>
     */
    public function cashHandovers(): HasMany
    {
        return $this->hasMany(DriverCashHandover::class)
            ->orderByDesc('handed_over_at')
            ->orderByDesc('id');
    }

    /**
     * Offsets, commission payments and their reversals, newest first.
     * Cash received FROM the driver is not here — that is a handover.
     *
     * @return HasMany<DriverSettlementEntry, $this>
     */
    public function settlementEntries(): HasMany
    {
        return $this->hasMany(DriverSettlementEntry::class)
            ->orderByDesc('settled_at')
            ->orderByDesc('id');
    }

    /** @return HasMany<DriverMonthlyStatement, $this> */
    public function monthlyStatements(): HasMany
    {
        return $this->hasMany(DriverMonthlyStatement::class)
            ->orderByDesc('year')
            ->orderByDesc('month');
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
            || $this->journeyDepartures()->exists()
            || $this->completedJourneyDepartures()->exists()
            || $this->assignments()->exists()
            || $this->hasFinancialHistory();
    }

    /**
     * Whether any financial record names this driver. A driver with money in
     * the ledger is never deleted under any circumstances — the collections,
     * handovers and settlements are the company's own accounting records, and
     * the foreign keys refuse the delete anyway, so the policy says no before
     * the database has to.
     */
    public function hasFinancialHistory(): bool
    {
        return $this->customerCollections()->exists()
            || $this->journeyCustomerCollections()->exists()
            || $this->cashHandovers()->exists()
            || $this->settlementEntries()->exists()
            || $this->collectionRefunds()->exists()
            || $this->monthlyStatements()->exists();
    }
}
