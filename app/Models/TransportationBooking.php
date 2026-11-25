<?php

namespace App\Models;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Enums\Transportation\TripType;
use App\Models\Concerns\LocksDriverLedgerEntry;
use Carbon\CarbonInterface;
use Database\Factories\TransportationBookingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Activity;

/**
 * One request for a car: who is travelling, where to, when, and — once the
 * dispatcher has dealt with it — for how much and with which driver.
 *
 * The model answers questions about a booking; it does not change its state.
 * Every lifecycle move and every driver assignment goes through an action in
 * App\Actions\Transportation, which is the only place the transition rules
 * are enforced, the only place the trail is written, and the only place the
 * activity log entry is made. Nothing here is mass-assignable from a public
 * request beyond what the guest legitimately supplies.
 *
 * @property-read int $total_passengers
 * @property-read string $whatsapp_url
 */
class TransportationBooking extends Model
{
    /** @use HasFactory<TransportationBookingFactory> */
    use HasFactory, SoftDeletes;

    use LocksDriverLedgerEntry;

    /**
     * Guest-supplied fields only. Price, status, driver, administrative notes
     * and the lifecycle timestamps are deliberately absent: they are written
     * with explicit assignment inside the domain actions, so a public payload
     * can never reach them even if a future caller passes the whole request
     * array through.
     */
    protected $fillable = [
        'customer_full_name',
        'customer_phone_country_code',
        'customer_phone_number',
        'customer_phone_e164',
        'customer_email',
        'customer_notes',
        'pickup_location',
        'pickup_latitude',
        'pickup_longitude',
        'dropoff_location',
        'dropoff_latitude',
        'dropoff_longitude',
        'address_details',
        'pickup_at',
        'trip_type',
        'return_at',
        'return_dropoff_location',
        'driver_waiting_requested',
        'estimated_waiting_minutes',
        'adults_count',
        'children_count',
        'young_children_count',
        'luggage_count',
    ];

    protected function casts(): array
    {
        return [
            'status' => TransportationBookingStatus::class,
            'trip_type' => TripType::class,
            'pickup_at' => 'datetime',
            'return_at' => 'datetime',
            // Cast to float rather than left as a decimal string: these are
            // a point on a map, handed straight to a map component, not an
            // amount of money. Nothing financial is stored as a float here —
            // see the decimal:2 casts below for the amounts that are.
            'pickup_latitude' => 'float',
            'pickup_longitude' => 'float',
            'dropoff_latitude' => 'float',
            'dropoff_longitude' => 'float',
            'driver_waiting_requested' => 'boolean',
            'estimated_waiting_minutes' => 'integer',
            'adults_count' => 'integer',
            'children_count' => 'integer',
            'young_children_count' => 'integer',
            'luggage_count' => 'integer',
            'confirmed_price_usd' => 'decimal:2',
            'driver_commission_percentage' => 'decimal:2',
            'driver_commission_amount_usd' => 'decimal:2',
            'in_review_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /**
     * The driver frozen onto this booking at completion — who actually ran
     * the trip, and therefore who a future settlement owes. Never the same
     * thing as driver(), which a reassignment can still move.
     *
     * @return BelongsTo<Driver, $this>
     */
    public function completedDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'completed_driver_id');
    }

    /**
     * Every assignment this booking has had, oldest first.
     *
     * @return HasMany<TransportationBookingAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(TransportationBookingAssignment::class)
            ->orderBy('created_at');
    }

    /**
     * The record that the driver took this fare from the customer, if one
     * has been made. hasOne because a booking carries one full-fare
     * collection — enforced by a unique index, not by convention.
     *
     * Its absence means nothing has been recorded, NOT that the customer did
     * not pay: completion and collection are separate events, and a completed
     * booking with no collection is flagged administratively rather than
     * assumed either way.
     *
     * @return HasOne<TransportationCustomerCollection, $this>
     */
    public function customerCollection(): HasOne
    {
        return $this->hasOne(TransportationCustomerCollection::class, 'transportation_booking_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'reviewed_by_admin_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'confirmed_by_admin_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'completed_by_admin_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'cancelled_by_admin_id');
    }

    /**
     * The administrative trail for this booking, newest first.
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

    /** @param  Builder<TransportationBooking>  $query */
    public function scopeUpcoming(Builder $query): void
    {
        $query->where('pickup_at', '>=', now());
    }

    /** @param  Builder<TransportationBooking>  $query */
    public function scopeUnassigned(Builder $query): void
    {
        $query->whereNull('driver_id');
    }

    /** @param  Builder<TransportationBooking>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [
            TransportationBookingStatus::Pending->value,
            TransportationBookingStatus::InReview->value,
            TransportationBookingStatus::Confirmed->value,
        ]);
    }

    public function isReturnTrip(): bool
    {
        return $this->trip_type === TripType::Return;
    }

    /**
     * Whether the trip itself is settled and its operational fields are
     * read-only — completed or cancelled.
     */
    public function isFinalised(): bool
    {
        return $this->status->isFinal();
    }

    /**
     * Where a return trip drops off. Falls back to the original pickup
     * rather than storing a copy, so correcting the pickup address does not
     * leave a stale return address behind.
     */
    public function effectiveReturnDropoffLocation(): ?string
    {
        if (! $this->isReturnTrip()) {
            return null;
        }

        return $this->return_dropoff_location ?? $this->pickup_location;
    }

    /** The pickup point as "lat, lng", or null when the guest gave no pin. */
    public function pickupCoordinates(): ?string
    {
        return self::formatCoordinates($this->pickup_latitude, $this->pickup_longitude);
    }

    /** The drop-off point as "lat, lng", or null when the guest gave no pin. */
    public function dropoffCoordinates(): ?string
    {
        return self::formatCoordinates($this->dropoff_latitude, $this->dropoff_longitude);
    }

    /**
     * The pickup point on OpenStreetMap, for a dispatcher who needs to see
     * where it is rather than read coordinates aloud.
     *
     * OpenStreetMap rather than a commercial map: it is the same data the
     * booking form's own map draws, so the dispatcher and the guest are
     * looking at one place, and it needs no account and no billing.
     */
    public function pickupMapUrl(): ?string
    {
        return self::mapUrl($this->pickup_latitude, $this->pickup_longitude);
    }

    public function dropoffMapUrl(): ?string
    {
        return self::mapUrl($this->dropoff_latitude, $this->dropoff_longitude);
    }

    private static function formatCoordinates(?float $latitude, ?float $longitude): ?string
    {
        if ($latitude === null || $longitude === null) {
            return null;
        }

        return number_format($latitude, 6, '.', '').', '.number_format($longitude, 6, '.', '');
    }

    private static function mapUrl(?float $latitude, ?float $longitude): ?string
    {
        if ($latitude === null || $longitude === null) {
            return null;
        }

        return sprintf(
            'https://www.openstreetmap.org/?mlat=%s&mlon=%s#map=18/%s/%s',
            number_format($latitude, 6, '.', ''),
            number_format($longitude, 6, '.', ''),
            number_format($latitude, 6, '.', ''),
            number_format($longitude, 6, '.', ''),
        );
    }

    /**
     * Everyone who needs a seat. Young children are counted: a child under
     * five still occupies the car, and the dispatcher is comparing against a
     * vehicle's seat count, not against a fare rule.
     *
     * The three categories are contiguous and non-overlapping — see
     * App\Enums\Transportation\TravelerCategory — so this sum counts every
     * traveller exactly once.
     */
    public function getTotalPassengersAttribute(): int
    {
        return $this->adults_count + $this->children_count + $this->young_children_count;
    }

    /**
     * The last moment the car is needed — the return leg when there is one,
     * extended by any agreed waiting time. Used for the scheduling context
     * shown when a driver is picked, so a long wait-and-return shows up as
     * the block of time it really is.
     */
    public function serviceEndsAt(): CarbonInterface
    {
        $end = $this->return_at ?? $this->pickup_at;

        if ($this->driver_waiting_requested && $this->estimated_waiting_minutes !== null && $this->return_at === null) {
            $end = $end->copy()->addMinutes($this->estimated_waiting_minutes);
        }

        return $end;
    }

    /**
     * Whether a customer payment has been recorded against this booking.
     *
     * Deliberately a question about the collection record and nothing else.
     * Neither `confirmed_at` nor `completed_at` may be read as an answer: a
     * price is an agreement and a completed trip is an operational fact.
     */
    public function hasRecordedCollection(): bool
    {
        return $this->customerCollection()->exists();
    }

    /**
     * A completed trip whose fare has not been accounted for — the thing the
     * dashboard highlights so collected cash cannot quietly go missing.
     */
    public function isAwaitingCollectionRecord(): bool
    {
        return $this->status === TransportationBookingStatus::Completed
            && ! $this->hasRecordedCollection();
    }

    /**
     * Whether a collection may be recorded against this booking at all.
     *
     * The fare has to be agreed and a driver has to be on the trip — there
     * is no amount to match and nobody to attribute the cash to otherwise —
     * and a cancelled booking is refused outright.
     */
    public function acceptsCollectionRecord(): bool
    {
        return $this->status !== TransportationBookingStatus::Cancelled
            && $this->confirmed_price_usd !== null
            && ($this->driver_id !== null || $this->completed_driver_id !== null);
    }

    /**
     * The driver a collection would be attributed to: the one who ran the
     * trip once it is completed, otherwise the one currently assigned.
     */
    public function collectingDriverId(): ?int
    {
        return $this->completed_driver_id ?? $this->driver_id;
    }

    /**
     * A click-to-chat link on the number as stored in E.164. wa.me wants the
     * digits only, so the leading "+" is stripped here rather than at every
     * call site.
     */
    public function getWhatsappUrlAttribute(): string
    {
        return 'https://wa.me/'.preg_replace('/\D/', '', (string) $this->customer_phone_e164);
    }
}
