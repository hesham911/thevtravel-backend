<?php

namespace App\Models;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Models\Concerns\LocksDriverLedgerEntry;
use App\Services\Journeys\JourneyExtras;
use App\Support\Journeys\JourneyBusinessDate;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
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
 * One actual execution of a journey: a vehicle, a driver, a guide, and the
 * bookings travelling together on it.
 *
 * This is where the operation's own facts live. A departure carries ONE
 * driver agreement and ONE guide agreement however many bookings are on
 * board, because one van driven once is one piece of work. Those agreements
 * used to sit on each booking, which made a merged departure owe the driver
 * and the guide once per customer; the ownership here is what prevents it.
 *
 * Both fees are fixed amounts entered by an administrator. Neither is
 * derived from booking revenue, from the journey's estimated costs, or from
 * the number of bookings, and neither moves when a customer is given a
 * discount.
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
     * A departure now holds a driver earning, so every write goes through the
     * settlement guard: freezing or changing one inside a month whose
     * statement is already closed is refused, the same way the transfer side
     * has always been.
     */
    use LocksDriverLedgerEntry;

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
            'reporting_egp_per_usd' => 'decimal:4',
            'actual_costs_recorded_at' => 'datetime',
            'estimate_snapshot' => 'array',
            'estimate_frozen_at' => 'datetime',
            // The operation's agreed obligations, in pounds — the currency
            // they were actually agreed in. The customer pays in dollars;
            // the driver and the guide are owed in EGP, and storing a
            // converted figure instead would make the agreement a derived
            // number whose original is nowhere.
            'agreed_transportation_fee_egp' => 'decimal:2',
            'transportation_fee_earned_egp' => 'decimal:2',
            'transportation_fee_paid_egp' => 'decimal:2',
            'transportation_fee_paid_at' => 'datetime',
            'agreed_guide_fee_egp' => 'decimal:2',
            'tour_guide_paid_egp' => 'decimal:2',
            'tour_guide_paid_at' => 'datetime',
            'completed_at' => 'datetime',
            // The reporting rate frozen at completion, so a later rate
            // change cannot rewrite a historical report.
            'completed_egp_per_usd' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Journey, $this> */
    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /**
     * The driver frozen on at completion — who actually drove, and therefore
     * who the settlement owes. Never the same thing as driver(), which may
     * still be changed while the departure is open.
     *
     * @return BelongsTo<Driver, $this>
     */
    public function completedDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'completed_driver_id');
    }

    /** @return BelongsTo<TourGuide, $this> */
    public function tourGuide(): BelongsTo
    {
        return $this->belongsTo(TourGuide::class);
    }

    /** @return BelongsTo<Admin, $this> */
    public function tourGuidePaidBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'tour_guide_paid_by_admin_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'completed_by_admin_id');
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

    /**
     * What this operation really cost, itemised — one row per expense.
     *
     * Dynamic because the budget is: an administrator defines whatever
     * expense items a journey has, so the realised side has to answer line
     * by line or the two can never be compared.
     *
     * The combined transportation fee and the guide fee are NOT among these.
     * They are agreed obligations in their own columns, each with its own
     * settlement record, and recording either here would subtract the same
     * money twice.
     *
     * @return HasMany<JourneyDepartureExpense, $this>
     */
    public function expenses(): HasMany
    {
        return $this->hasMany(JourneyDepartureExpense::class, 'journey_departure_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function transportationFeePaidBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'transportation_fee_paid_by_admin_id');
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

    /**
     * Whether this operation is one private customer's exclusive vehicle.
     *
     * True for the standalone private departure, which is the ordinary case
     * for a private booking: one booking, one van. It is what lets the
     * vehicle rules offer a private car here and refuse one on a shared
     * departure.
     */
    public function isExclusivePrivate(): bool
    {
        $bookings = $this->eligibleBookings();

        return $bookings->count() === 1
            && $bookings->first()?->booking_type === JourneyBookingType::Private;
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

        // A private customer's own van is a private car while it seats them;
        // everything else is sized from the combined party, which is the
        // whole point of merging.
        if ($this->isExclusivePrivate() && VehicleCategory::PrivateCar->seats($passengers)) {
            return VehicleCategory::PrivateCar;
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
     * Whether any realised expense has been entered at all. Asked before
     * showing a realised total, so a departure with nothing recorded shows
     * the estimate rather than a zero that reads as "it cost nothing".
     *
     * The agreed fees are deliberately not counted here: they are the
     * obligations, known from the moment they are agreed, and a departure
     * whose fees are set but whose expenses are not yet in has recorded no
     * actual expenses.
     */
    public function hasActualExpenses(): bool
    {
        return $this->expenses->isNotEmpty();
    }

    /**
     * Whether any recorded expense is still an unanswered question.
     *
     * The reason the realised total can be null even with lines present. A
     * Pending line is a cost nobody has established, and reading it as zero
     * would report a profit that includes money the company is about to
     * spend.
     */
    public function hasUnresolvedExpenses(): bool
    {
        return $this->expenses->contains(
            fn (JourneyDepartureExpense $expense): bool => $expense->leavesCostUnknown()
        );
    }

    /**
     * The realised EXPENSES in EGP, excluding the two agreed obligations.
     *
     * Null when there is nothing recorded, and null while any line is
     * Pending. Never a zero standing in for an unknown: that is the one
     * substitution a margin report cannot survive, because it reads as good
     * news.
     *
     * The transportation fee and the guide fee are NOT in this figure. Each
     * is an agreed obligation with its own column and its own settlement
     * record, counted once by JourneyDepartureCosting. Adding them
     * here would be the double-count this correction exists to remove.
     */
    public function actualExpensesEgp(): ?string
    {
        if (! $this->hasActualExpenses() || $this->hasUnresolvedExpenses()) {
            return null;
        }

        return Egp::add(...$this->expenses
            ->map(fn (JourneyDepartureExpense $expense): string => $expense->contributionEgp())
            ->all());
    }

    // ── Agreed operational obligations ───────────────────────────────────

    /**
     * The rate this operation's pounds are reported in dollars at.
     *
     * The rate recorded on the departure once there is one — set the first
     * time a figure here needed converting and immutable thereafter — and
     * the configured rate until then. One rate per operation, so a
     * historical report cannot be rewritten by the office updating the
     * exchange rate, and two figures on the same departure can never be
     * converted at two different rates.
     *
     * Null when no rate is configured at all, which makes every USD figure
     * on this departure null rather than guessed.
     */
    public function reportingRate(): ?string
    {
        return $this->reporting_egp_per_usd ?? JourneyPricingSetting::egpPerUsd();
    }

    /**
     * The budget frozen when this operation completed, if it has.
     *
     * A completed departure's expectation is a historical fact. Reading it
     * from here rather than recomputing it is what stops a later cost edit,
     * expense rename or rate change from rewriting the variance on a morning
     * that has already happened.
     *
     * @return array<string, mixed>|null
     */
    public function frozenEstimate(): ?array
    {
        $snapshot = $this->estimate_snapshot;

        return is_array($snapshot) && $snapshot !== [] ? $snapshot : null;
    }

    public function hasFrozenEstimate(): bool
    {
        return $this->frozenEstimate() !== null;
    }

    /** Whether the company has recorded paying the guide for this departure. */
    public function isTourGuidePaid(): bool
    {
        return $this->tour_guide_paid_at !== null;
    }

    public function isCompleted(): bool
    {
        return $this->status === JourneyDepartureStatus::Completed;
    }

    /**
     * What the company agreed to pay for running this departure, in EGP:
     * one combined transportation fee and one guide fee.
     *
     * The transportation fee covers the vehicle AND the driver together,
     * because that is the single amount the company actually agrees with
     * the driver — 8,500 EGP for the microbus and the man driving it. There
     * is no separate van rental and no separate wage to add, and there used
     * to be a second column for the van, which meant the same money could
     * be subtracted twice.
     *
     * Counted once each however many bookings travel, which is the whole
     * point of owning them here. Null is not zero: an unagreed fee is an
     * unanswered question, so the total is null while either is missing
     * rather than reporting a cost of nothing.
     *
     * @return array{transportation: string|null, guide: string|null, total: string|null}
     */
    public function agreedOperationalFeesEgp(): array
    {
        $transportation = $this->agreed_transportation_fee_egp === null
            ? null
            : Egp::of($this->agreed_transportation_fee_egp);
        $guide = $this->agreed_guide_fee_egp === null ? null : Egp::of($this->agreed_guide_fee_egp);
        $guideApplies = $this->requiresGuideService();

        // A journey that runs without a guide owes no guide fee, so the
        // total is the transportation fee alone. That is not a zero standing
        // in for an unknown — there is no obligation to know about — and it
        // is the difference between an operation that can be closed and one
        // that waits forever for a fee nobody will ever agree.
        $total = match (true) {
            $transportation === null => null,
            ! $guideApplies => $transportation,
            $guide === null => null,
            default => Egp::add($transportation, $guide),
        };

        return [
            'transportation' => $transportation,
            'guide' => $guideApplies ? $guide : null,
            'guide_applies' => $guideApplies,
            'total' => $total,
        ];
    }

    /**
     * Whether this operation includes a tour guide's service.
     *
     * Answered from the journey's configuration and the bookings on board,
     * never from an assignment: a guide who should not be on this departure
     * being assigned to it is a mistake to refuse, not a fact to infer an
     * obligation from. A journey with no guide service answers false; one
     * that includes a guide in its price answers true; one that offers a
     * guide as an extra answers true only for the departures somebody
     * actually chose it on.
     */
    public function requiresGuideService(): bool
    {
        $extras = app(JourneyExtras::class);

        if (! $extras->hasGuideService($this->journey)) {
            return false;
        }

        if (! $extras->isGuideServiceOptional($this->journey)) {
            return true;
        }

        foreach ($this->eligibleBookings() as $booking) {
            if (in_array($this->journey->guide_service_item_key, $booking->selectedOptionKeys(), true)) {
                return true;
            }
        }

        return false;
    }

    /** Whether any operational fee this departure actually owes is unagreed. */
    public function hasUnagreedFees(): bool
    {
        if ($this->agreed_transportation_fee_egp === null) {
            return true;
        }

        return $this->requiresGuideService() && $this->agreed_guide_fee_egp === null;
    }

    /**
     * Whether the company has recorded paying the driver the agreed
     * transportation fee. Separate from the obligation and from completion:
     * a driver who has not been paid has still earned it.
     */
    public function isTransportationFeePaid(): bool
    {
        return $this->transportation_fee_paid_at !== null;
    }

    /**
     * What is still owed on the transportation fee, in EGP.
     *
     * Null while no fee has been agreed — an unknown obligation has no
     * outstanding amount, and reporting zero would say the company owes
     * nothing.
     */
    public function outstandingTransportationFeeEgp(): ?string
    {
        if ($this->agreed_transportation_fee_egp === null) {
            return null;
        }

        return $this->isTransportationFeePaid() ? Egp::ZERO : Egp::of($this->agreed_transportation_fee_egp);
    }

    /**
     * Revenue of the bookings actually travelling, read from their own
     * agreed prices. The operation never writes a price; it only reads them.
     */
    public function bookedRevenue(): string
    {
        return Money::add(...$this->eligibleBookings()
            ->map(fn (JourneyBooking $booking): ?string => $booking->final_price_amount ?? $booking->original_price_amount)
            ->all());
    }

    // ── Scopes ───────────────────────────────────────────────────────────

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', '!=', JourneyDepartureStatus::Cancelled->value);
    }

    public function scopeUpcoming(Builder $query): Builder
    {
        return $query->whereDate('departure_date', '>=', JourneyBusinessDate::today()->toDateString())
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
