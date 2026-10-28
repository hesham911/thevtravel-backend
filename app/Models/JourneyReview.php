<?php

namespace App\Models;

use App\Enums\Journeys\JourneyReviewStatus;
use Database\Factories\JourneyReviewFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * What a customer wrote about their journey.
 *
 * The customer's words and rating are written once, by SubmitJourneyReview,
 * and are never edited afterwards — not by a moderator, not by publication.
 * Everything a moderator may change is a separate column, and the model
 * offers no method that rewrites `rating` or `comment`.
 *
 * Verified and published are different questions and are answered by
 * different things:
 *
 *   isVerified()   the journey behind this review was actually performed.
 *                  A fact about the booking, read from the booking.
 *   isPublic()     a moderator approved this review for display.
 *
 * Deriving the first from the second is how a company ends up labelling an
 * experience that never happened as a verified journey, so nothing here
 * does.
 */
class JourneyReview extends Model
{
    /** @use HasFactory<JourneyReviewFactory> */
    use HasFactory;

    /**
     * The customer's own content, written once at submission. Moderation
     * columns are deliberately absent: they are set by the moderation
     * actions with explicit assignment.
     */
    protected $fillable = [
        'journey_booking_id',
        'journey_id',
        'rating',
        'comment',
        'submitted_at',
        'submitted_locale',
        'display_name',
        'photo_publication_consent_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => JourneyReviewStatus::class,
            'rating' => 'integer',
            'submitted_at' => 'datetime',
            'photo_publication_consent_at' => 'datetime',
            'published_at' => 'datetime',
            'moderated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<JourneyBooking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(JourneyBooking::class, 'journey_booking_id');
    }

    /** @return BelongsTo<Journey, $this> */
    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    /** @return HasMany<JourneyReviewPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(JourneyReviewPhoto::class)->ordered();
    }

    /**
     * The photos the public may actually see: approved one by one by a
     * moderator, and only while the customer's publication consent stands.
     *
     * @return Collection<int, JourneyReviewPhoto>
     */
    public function publishablePhotos(): Collection
    {
        if (! $this->hasPhotoPublicationConsent()) {
            return new Collection;
        }

        return $this->photos()->published()->with('media')->get();
    }

    /** @return BelongsTo<Admin, $this> */
    public function moderatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'moderated_by_admin_id');
    }

    public function isPublic(): bool
    {
        return $this->status->isPublic();
    }

    public function hasPhotoPublicationConsent(): bool
    {
        return $this->photo_publication_consent_at !== null;
    }

    /**
     * Whether this review stands on a journey that was actually performed.
     *
     * Read from the booking's own execution record, never from the review's
     * moderation status, and never from the mere existence of a booking: a
     * confirmed booking that never ran is not a completed journey, and
     * calling it verified would be a false claim about an experience.
     */
    public function isVerified(): bool
    {
        $booking = $this->relationLoaded('booking') ? $this->booking : $this->booking()->first();

        return $booking !== null && $booking->isCompleted();
    }

    /**
     * The month a reader sees beside the review — when the journey was
     * travelled, not when the review was typed.
     */
    public function travelledOn(): ?Carbon
    {
        $booking = $this->relationLoaded('booking') ? $this->booking : $this->booking()->first();

        return $booking?->travel_date;
    }

    /**
     * How a customer is shown publicly: a first name and a surname initial,
     * the form the site has always used ("Sarah M."). Derived once at
     * submission; the full name stays on the booking and is never served.
     */
    public static function displayNameFor(string $fullName): string
    {
        $parts = preg_split('/\s+/', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return __('api.journey_reviews.anonymous_traveller');
        }

        $first = Str::limit($parts[0], 40, '');

        if (count($parts) === 1) {
            return $first;
        }

        return $first.' '.Str::upper(Str::substr(end($parts), 0, 1)).'.';
    }

    /** @param  Builder<JourneyReview>  $query */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', JourneyReviewStatus::Published->value);
    }

    /**
     * Published reviews that carry at least one publicly approved photo —
     * the Traveler Moments collage. Consent is part of the condition, so a
     * review whose customer never agreed to publication is not in it
     * whatever a moderator ticked.
     *
     * @param  Builder<JourneyReview>  $query
     */
    public function scopeWithPublicPhotos(Builder $query): void
    {
        $query->published()
            ->whereNotNull('photo_publication_consent_at')
            ->whereHas('photos', fn (Builder $photos) => $photos->where('is_published', true));
    }
}
