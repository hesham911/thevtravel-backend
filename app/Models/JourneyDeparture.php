<?php

namespace App\Models;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Support\Pricing\Egp;
use Database\Factories\JourneyDepartureFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\Activitylog\Models\Activity;

/**
 * One actual execution of a journey: a vehicle, a guide, and the Group
 * bookings travelling together on it.
 *
 * The operational layer above the customer's booking, and strictly above it.
 * Nothing on this model writes a price, a discount, an exchange rate or a
 * booking status; the revenue figures here are READ from each booking's own
 * immutable snapshot. Merging two bookings changes what the operation pays,
 * never what either customer owes.
 *
 * Group only. A Private booking was sold an exclusive vehicle and is never
 * put on a shared departure.
 *
 * Eligible bookings
 * -----------------
 * Cancelled bookings stay attached — their history is worth keeping — but
 * are excluded from the passenger count, the vehicle decision and the
 * revenue. The van is sized for the people actually coming. That is what
 * `eligibleBookings()` means, and every operational figure on this model
 * goes through it.
 *
 * Estimated vs realised cost
 * --------------------------
 * The estimate is derived from the journey's configured EGP costs at today's
 * rate; the `actual_*` columns are what was really paid. They are reported
 * side by side and never merged, because an estimate that silently becomes
 * the accounting record makes every later margin report meaningless.
 */
class JourneyDeparture extends Model
{
    /** @use HasFactory<JourneyDepartureFactory> */
    use HasFactory;

    /**
     * Nothing operationally meaningful is mass-assignable. The reference,
     * the status, the vehicle and every cost column are written by the
     * actions in App\Actions\Journeys, so a request payload cannot reach
     * them even if a future caller passes a whole array through.
     */
    protected $fillable = [
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => JourneyDepartureStatus::class,
            'vehicle_category' => VehicleCategory::class,
            'departure_date' => 'date',
            'needs_review_at' => 'datetime',
            // Decimal strings, not floats: these are summed against booking
            // revenue, which is BCMath throughout.
            'actual_vehicle_cost_egp' => 'string',
            'actual_guide_cost_egp' => 'string',
            'actual_permit_cost_egp' => 'string',
            'actual_meal_cost_egp' => 'string',
            'actual_extra_cost_egp' => 'string',
            'actual_egp_per_usd' => 'decimal:4',
            'actual_costs_recorded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Journey, $this> */
    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    /**
     * Current booking links, cancelled bookings included. Earlier assignments
     * remain in the activity trail after an explicit removal or reassignment.
     *
     * @return HasMany<JourneyBooking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(JourneyBooking::class, 'journey_departure_id');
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
     * The change history an operations screen shows. Written by the
     * assignment actions through the shared activity log, so this is a read
     * of the same trail the rest of the dashboard uses.
     *
     * @return MorphMany<Activity, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject')->latest();
    }

    // ── Operational figures ───────────────────────────────────────────────

    /**
     * The bookings that are actually travelling: everything except the
     * cancelled ones.
     *
     * @return Collection<int, JourneyBooking>
     */
    public function eligibleBookings(): Collection
    {
        return $this->bookings
            ->reject(fn (JourneyBooking $booking): bool => $booking->status === JourneyBookingStatus::Cancelled)
            ->values();
    }

    /** Travellers on board, infants included — what the vehicle must seat. */
    public function passengerCount(): int
    {
        return (int) $this->eligibleBookings()
            ->sum(fn (JourneyBooking $booking): int => $booking->total_travellers);
    }

    /**
     * The vehicle this many travellers need — derived from the combined
     * count, which is the whole point of merging. Null when nobody is on
     * board yet, or when the party has outgrown the largest vehicle (which
     * the assignment action refuses to let happen).
     */
    public function requiredVehicle(): ?VehicleCategory
    {
        $passengers = $this->passengerCount();

        if ($passengers < 1) {
            return null;
        }

        return $passengers <= VehicleCategory::Minibus->maxCapacity()
            ? VehicleCategory::forGroupSize($passengers)
            : null;
    }

    /**
     * The vehicle going out: what an administrator recorded, or the one the
     * party needs if they have not recorded anything.
     */
    public function operationalVehicle(): ?VehicleCategory
    {
        return $this->vehicle_category ?? $this->requiredVehicle();
    }

    public function vehicleCapacity(): ?int
    {
        return $this->operationalVehicle()?->maxCapacity();
    }

    /**
     * Whether the recorded vehicle is smaller than the party now on board —
     * the state a merge from eight to nine creates if the microbus is left
     * in place.
     */
    public function isVehicleUndersized(): bool
    {
        $vehicle = $this->vehicle_category;

        return $vehicle !== null && $this->passengerCount() > $vehicle->maxCapacity();
    }

    /** Seats left before the largest vehicle the operation runs is full. */
    public function remainingCapacity(): int
    {
        return max(0, VehicleCategory::Minibus->maxCapacity() - $this->passengerCount());
    }

    public function needsReview(): bool
    {
        return $this->needs_review_at !== null;
    }

    /**
     * Whether any realised cost has been entered. Asked before showing a
     * realised total, so a departure with nothing recorded shows the
     * estimate rather than a zero that reads as "it cost nothing".
     */
    public function hasActualCosts(): bool
    {
        return Egp::parse($this->actual_vehicle_cost_egp) !== null
            || Egp::parse($this->actual_guide_cost_egp) !== null
            || Egp::parse($this->actual_permit_cost_egp) !== null
            || Egp::parse($this->actual_meal_cost_egp) !== null
            || Egp::parse($this->actual_extra_cost_egp) !== null;
    }

    /**
     * The realised cost in EGP, or null when nothing has been recorded. A
     * line left blank counts as zero only once at least one line is filled:
     * at that point somebody is entering the real figures and a blank means
     * "nothing was spent on this", which is a statement rather than a gap.
     */
    public function actualCostEgp(): ?string
    {
        if (! $this->hasActualCosts()) {
            return null;
        }

        return Egp::add(
            $this->actual_vehicle_cost_egp,
            $this->actual_guide_cost_egp,
            $this->actual_permit_cost_egp,
            $this->actual_meal_cost_egp,
            $this->actual_extra_cost_egp,
        );
    }

    // ── Scopes ───────────────────────────────────────────────────────────

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', JourneyDepartureStatus::Cancelled->value);
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->whereDate('departure_date', '>=', now()->toDateString())
            ->orderBy('departure_date');
    }

    /** Departures a Group booking on this journey and date could join. */
    public function scopeMergeableWith(Builder $query, JourneyBooking $booking): Builder
    {
        // The active condition is restated rather than chained through
        // scopeActive(): a scope calling a sibling scope is resolved at
        // runtime and invisible to static analysis.
        return $query->where('status', '!=', JourneyDepartureStatus::Cancelled->value)
            ->where('journey_id', $booking->journey_id)
            ->whereDate('departure_date', $booking->travel_date->toDateString());
    }
}
