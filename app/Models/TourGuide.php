<?php

namespace App\Models;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Support\Journeys\JourneyBusinessDate;
use Database\Factories\TourGuideFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A tour guide the company works with.
 *
 * Managed only from the dashboard — no guide portal, no guide login, no
 * guide-facing API, exactly as with drivers.
 *
 * A guide holds no balance. Each booking they work carries the lump sum
 * agreed for it and the record of that one payment, so a guide's financial
 * history is the list of their bookings rather than a ledger of its own.
 * That is deliberate: there is no running account to reconcile, because the
 * company pays the full amount once, before the journey.
 *
 * @property-read string $languages_summary
 */
class TourGuide extends Model
{
    /** @use HasFactory<TourGuideFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'phone_number',
        'whatsapp_number',
        'email',
        'languages',
        'is_active',
        'internal_notes',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'languages' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The departures this guide is on. The operation, not each customer's
     * booking: a guide taking three merged parties around for a day is on one
     * departure and owed one fee.
     *
     * @return HasMany<JourneyDeparture, $this>
     */
    public function journeyDepartures(): HasMany
    {
        return $this->hasMany(JourneyDeparture::class);
    }

    /**
     * Departures still ahead of this guide, soonest first — the scheduler's
     * "what is this guide doing next" list.
     *
     * @return HasMany<JourneyDeparture, $this>
     */
    public function upcomingJourneyDepartures(): HasMany
    {
        return $this->journeyDepartures()
            ->whereDate('departure_date', '>=', JourneyBusinessDate::today()->toDateString())
            ->where('status', '!=', JourneyDepartureStatus::Cancelled->value)
            ->orderBy('departure_date');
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
     * The dashboard's administrative trail for this guide, newest first.
     *
     * @return MorphMany<Model, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(config('activitylog.activity_model'), 'subject')
            ->latest();
    }

    /** @param  Builder<TourGuide>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Whether this guide may be put on a booking at all. Kept on the model so
     * the Filament select and the assignment action answer the question the
     * same way.
     */
    public function isAssignable(): bool
    {
        return $this->is_active && $this->deleted_at === null;
    }

    /** Whether this guide works in a language, by the frontend's language code. */
    public function speaks(string $language): bool
    {
        return in_array($language, $this->languages ?? [], strict: true);
    }

    public function getLanguagesSummaryAttribute(): string
    {
        return implode(', ', $this->languages ?? []);
    }

    /**
     * Whether any departure has ever named this guide. A guide with history
     * is never deleted — deactivation is how a guide stops being used — and a
     * guide the company has paid is part of its accounting records.
     */
    public function hasBookingHistory(): bool
    {
        return $this->journeyDepartures()->exists();
    }
}
