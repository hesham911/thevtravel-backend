<?php

namespace App\Models;

use App\Enums\Journeys\DriverCompensationType;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Models\Concerns\LocksDriverLedgerEntry;
use App\Support\Transportation\Money;
use Carbon\CarbonInterface;
use Database\Factories\JourneyBookingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One booked journey: who is travelling, on what date, for how much, with
 * which driver and which guide — and what actually happened.
 *
 * The model answers questions about a booking; it never changes its state.
 * Every lifecycle move, every assignment and every financial record goes
 * through an action in App\Actions\Journeys, which is the only place the
 * transition rules are enforced, the only place the trail is written and the
 * only place the activity log entry is made.
 *
 * Four facts are tracked independently, and no one of them may be read as
 * another (the methods below are named so the distinction is hard to miss):
 *
 *   isCompleted()          the journey was performed
 *   isCustomerCollected()  the driver took the customer's cash
 *   isTourGuidePaid()      the company paid the guide
 *   driver settlement      lives in the shared driver ledger
 *
 * @property-read string|null $price_difference
 * @property-read string $whatsapp_url
 * @property-read int $total_travellers
 */
class JourneyBooking extends Model implements HasMedia
{
    /** @use HasFactory<JourneyBookingFactory> */
    use HasFactory, InteractsWithMedia, SoftDeletes;

    use LocksDriverLedgerEntry;

    /** A guest submitted this booking through the public endpoint. */
    public const SOURCE_PUBLIC = 'public';

    /** An administrator entered it in the dashboard for a customer. */
    public const SOURCE_ADMIN = 'admin';

    /**
     * How much notice makes a cancellation free of charge. Expressed here
     * once so the action, the warning in the dashboard and the tests all
     * mean the same 48 hours.
     */
    public const FREE_CANCELLATION_NOTICE_HOURS = 48;

    /** The booking's own photos, uploaded by an administrator. Private. */
    public const PHOTO_COLLECTION = 'booking_photos';

    /**
     * Customer-supplied fields only. Price, status, assignments, the review
     * token, administrative notes and every lifecycle timestamp are absent
     * on purpose: they are written with explicit assignment inside the
     * domain actions, so a public payload can never reach them even if a
     * future caller passes a whole request array through.
     */
    protected $fillable = [
        'customer_full_name',
        'customer_phone_country_code',
        'customer_phone_number',
        'customer_phone_e164',
        'customer_email',
        'customer_notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => JourneyBookingStatus::class,
            'booking_type' => JourneyBookingType::class,
            'vehicle_category' => VehicleCategory::class,
            'driver_compensation_type' => DriverCompensationType::class,
            'requested_travel_date' => 'date',
            'travel_date' => 'date',
            'original_priced_for_date' => 'date',
            'original_price_breakdown' => 'array',
            'adults_count' => 'integer',
            'children_count' => 'integer',
            'traveler_count' => 'integer',
            // Decimal strings: the cost-model snapshot feeds BCMath, and a
            // float rate would reintroduce the drift the pricing path avoids.
            'egp_per_usd_used' => 'string',
            'markup_percentage_used' => 'string',
            'operating_cost_egp' => 'string',
            'operating_cost_usd' => 'decimal:2',
            'original_price_amount' => 'decimal:2',
            'original_base_adult_price' => 'decimal:2',
            'final_price_amount' => 'decimal:2',
            'tour_guide_fee_amount' => 'decimal:2',
            'tour_guide_paid_amount' => 'decimal:2',
            'driver_compensation_amount' => 'decimal:2',
            'driver_compensation_percentage' => 'decimal:2',
            'driver_compensation_earned_amount' => 'decimal:2',
            'price_overridden_at' => 'datetime',
            'tour_guide_paid_at' => 'datetime',
            'review_access_revoked_at' => 'datetime',
            'in_review_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_with_free_notice' => 'boolean',
        ];
    }

    /**
     * The booking's own photographs, uploaded by an administrator during or
     * after the journey.
     *
     * On the private disk, never the public one: these are photographs of
     * identifiable customers taken on their holiday. They reach a browser
     * only through a route that checks the booking's review token or an
     * administrator's session, and a published one only after a moderator
     * has approved that particular photo (see JourneyReviewPhoto).
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::PHOTO_COLLECTION)
            ->useDisk('local')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    /** @return BelongsTo<Journey, $this> */
    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    /** @return HasMany<JourneyBookingChild, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(JourneyBookingChild::class)->orderBy('position')->orderBy('id');
    }

    /** @return BelongsTo<TourGuide, $this> */
    public function tourGuide(): BelongsTo
    {
        return $this->belongsTo(TourGuide::class);
    }

    /** @return BelongsTo<Driver, $this> */
    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /**
     * The driver frozen onto this booking at completion — who actually ran
     * the journey, and therefore who the settlement owes. Never the same
     * thing as driver(), which a reassignment can still move.
     *
     * @return BelongsTo<Driver, $this>
     */
    public function completedDriver(): BelongsTo
    {
        return $this->belongsTo(Driver::class, 'completed_driver_id');
    }

    /** @return HasOne<JourneyCustomerCollection, $this> */
    public function customerCollection(): HasOne
    {
        return $this->hasOne(JourneyCustomerCollection::class);
    }

    /** @return HasOne<JourneyReview, $this> */
    public function review(): HasOne
    {
        return $this->hasOne(JourneyReview::class);
    }

    /** @return BelongsTo<Admin, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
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

    /** @return BelongsTo<Admin, $this> */
    public function tourGuidePaidBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'tour_guide_paid_by_admin_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function priceOverriddenBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'price_overridden_by_admin_id');
    }

    /**
     * The dashboard's administrative trail for this booking, newest first.
     *
     * @return MorphMany<Model, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(config('activitylog.activity_model'), 'subject')
            ->latest();
    }

    /**
     * The merged operational departure this booking travels on, if an
     * administrator has assigned it to one.
     *
     * Null for every Private booking — a Private booking is an exclusive
     * vehicle and never shares — and for any Group booking still waiting to
     * be merged. One column, so a booking cannot be on two departures at
     * once by construction.
     *
     * @return BelongsTo<JourneyDeparture, $this>
     */
    public function departure(): BelongsTo
    {
        return $this->belongsTo(JourneyDeparture::class, 'journey_departure_id');
    }

    // ── The cost-based pricing model ────────────────────────────────────

    /**
     * Whether this booking was priced by the cost model.
     *
     * False means it predates it and carries the old per-person catalogue
     * price. That is a true fact about the booking, not a defect: every
     * screen reading the new columns has to treat null as "legacy pricing"
     * rather than as missing data, because nothing was ever backfilled and
     * nothing should be.
     */
    public function usesCostBasedPricing(): bool
    {
        return $this->pricing_model_version !== null;
    }

    public function isGroupBooking(): bool
    {
        return $this->booking_type === JourneyBookingType::Group;
    }

    public function isPrivateBooking(): bool
    {
        return $this->booking_type === JourneyBookingType::Private;
    }

    public function isAssignedToDeparture(): bool
    {
        return $this->journey_departure_id !== null;
    }

    // ── Money ───────────────────────────────────────────────────────────

    /**
     * What the customer owes: the agreed price once there is one, the
     * backend's own quote until then. Never a figure the frontend sent.
     */
    public function payablePrice(): string
    {
        return Money::of($this->final_price_amount ?? $this->original_price_amount);
    }

    /**
     * How far the agreed price moved from the quote. Positive means the
     * customer is paying more than the calculation; null while no final
     * price has been agreed. Derived, never stored as a third number.
     */
    public function getPriceDifferenceAttribute(): ?string
    {
        if ($this->final_price_amount === null) {
            return null;
        }

        return Money::subtract($this->final_price_amount, $this->original_price_amount);
    }

    public function hasPriceOverride(): bool
    {
        return $this->price_overridden_at !== null;
    }

    /**
     * What this journey is expected to earn before any other expense:
     * the agreed customer price less the guide's fixed fee and the driver's
     * agreed compensation.
     *
     * A planning figure, not cash: it says nothing about what has been
     * collected, what the driver is still holding or what the company has
     * actually paid out. Null until there is a final price to compute it
     * from; costs not yet agreed count as zero and the caller is expected to
     * say so (see the Filament financials section).
     */
    public function expectedGrossMargin(): ?string
    {
        if ($this->final_price_amount === null) {
            return null;
        }

        return Money::subtract(
            $this->final_price_amount,
            $this->tour_guide_fee_amount ?? Money::ZERO,
            $this->agreedDriverCompensation() ?? Money::ZERO,
        );
    }

    /**
     * What the driver was promised for this journey, by the agreement on the
     * booking: the flat amount, or the percentage applied to the final price.
     * Null while nothing has been agreed, or while a percentage agreement has
     * no final price to apply itself to.
     */
    public function agreedDriverCompensation(): ?string
    {
        return match ($this->driver_compensation_type) {
            DriverCompensationType::Fixed => $this->driver_compensation_amount === null
                ? null
                : Money::of($this->driver_compensation_amount),
            DriverCompensationType::Percentage => $this->final_price_amount === null || $this->driver_compensation_percentage === null
                ? null
                : Money::percentageOf($this->final_price_amount, $this->driver_compensation_percentage),
            null => null,
        };
    }

    // ── The four independent facts ──────────────────────────────────────

    public function isCompleted(): bool
    {
        return $this->status === JourneyBookingStatus::Completed;
    }

    public function isCancelled(): bool
    {
        return $this->status === JourneyBookingStatus::Cancelled;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /** Whether the driver's collection of the customer's cash is recorded. */
    public function isCustomerCollected(): bool
    {
        return $this->customerCollection()->exists();
    }

    /** Whether the company has recorded paying the guide. */
    public function isTourGuidePaid(): bool
    {
        return $this->tour_guide_paid_at !== null;
    }

    /**
     * What the customer still owes after what has been collected. Clamped at
     * zero: an outstanding amount is never reported as negative.
     */
    public function outstandingCustomerAmount(): string
    {
        return Money::atLeastZero(
            Money::subtract($this->payablePrice(), $this->customerCollection?->amount ?? Money::ZERO)
        );
    }

    // ── Cancellation ───────────────────────────────────────────────────

    /**
     * Whether a cancellation made now would carry the full free-cancellation
     * notice. The journey is treated as starting at the beginning of the
     * travel date, which is the earliest it could — the conservative reading,
     * since assuming a later start would hand out free cancellations the
     * policy does not allow.
     */
    public function hasFreeCancellationNotice(?CarbonInterface $at = null): bool
    {
        $at = $at ?? now();

        return $at->copy()->addHours(self::FREE_CANCELLATION_NOTICE_HOURS)
            ->lessThanOrEqualTo($this->travel_date->copy()->startOfDay());
    }

    // ── Customer review access ─────────────────────────────────────────

    /**
     * Whether the review link may be opened at all.
     *
     * Deliberately not "is the journey completed": a customer may write
     * their review during the journey or straight after it, and waiting for
     * an administrator to mark the booking completed would close the door on
     * exactly the moment they are most likely to write. A confirmed booking
     * is the gate, because an unconfirmed request is not yet a journey, and
     * a cancelled or revoked one is closed.
     */
    public function allowsReviewAccess(): bool
    {
        return $this->isConfirmed()
            && ! $this->isCancelled()
            && $this->review_access_revoked_at === null
            && $this->deleted_at === null;
    }

    /**
     * The customer-facing review address, for the QR code and WhatsApp.
     *
     * Built against the public site's own base URL — the same one canonical
     * links and the sitemap use — because the review page is a page of the
     * frontend application, not of this API.
     */
    public function reviewUrl(): string
    {
        return rtrim((string) config('seo.public_base_url'), '/').'/journey-review/'.$this->review_token;
    }

    /**
     * A WhatsApp link that opens a chat with this customer, with the review
     * address already written into the message. The company sends it by
     * hand: nothing here messages anybody.
     */
    public function reviewWhatsappUrl(): string
    {
        return 'https://wa.me/'.ltrim($this->customer_phone_e164, '+')
            .'?text='.rawurlencode(__('admin.journey_bookings.review_whatsapp_message', [
                'name' => $this->customer_full_name,
                'journey' => $this->journey?->title ?? '',
                'url' => $this->reviewUrl(),
            ]));
    }

    public function getWhatsappUrlAttribute(): string
    {
        return 'https://wa.me/'.ltrim($this->customer_phone_e164, '+');
    }

    public function getTotalTravellersAttribute(): int
    {
        return $this->adults_count + $this->children_count;
    }

    /**
     * The booking's photos in upload order — what the customer is offered on
     * the review page and what a moderator picks from.
     *
     * @return Collection<int, Media>
     */
    public function photos()
    {
        return $this->getMedia(self::PHOTO_COLLECTION)->sortBy('order_column')->values();
    }

    // ── Scopes ─────────────────────────────────────────────────────────

    /** @param  Builder<JourneyBooking>  $query */
    public function scopeUpcoming(Builder $query): void
    {
        $query->whereDate('travel_date', '>=', now()->toDateString())
            ->whereNull('cancelled_at');
    }

    /** @param  Builder<JourneyBooking>  $query */
    public function scopeAwaitingGuidePayment(Builder $query): void
    {
        $query->whereNotNull('tour_guide_id')
            ->whereNull('tour_guide_paid_at')
            ->whereNull('cancelled_at');
    }
}
