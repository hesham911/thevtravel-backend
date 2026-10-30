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
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * What a customer wrote about their journey.
 *
 * The customer's words and rating are written once, by SubmitJourneyReview,
 * and are never edited afterwards — not by a moderator, not by publication.
 * Everything a moderator may change is a separate column, and the model
 * offers no method that rewrites `rating` or `comment`.
 *
 * A review may also be written by an administrator — for a journey that ran
 * before this system existed, or for a customer who phoned instead of
 * scanning. Those rows have no booking and carry `created_by_admin_id`.
 * They are ordinary rows in this same table: one review model, one
 * moderation path, one public contract.
 *
 * Verified and published are different questions and are answered by
 * different things:
 *
 *   isVerified()   the journey behind this review was actually performed.
 *                  A fact about the booking, read from the booking. An
 *                  admin-written review with no booking is never verified,
 *                  however it was approved.
 *   isPublic()     a moderator approved the words for the Reviews tab.
 *   showsPhotosPublicly()
 *                  a moderator approved the photographs for Traveler
 *                  Moments. A SEPARATE decision: the words and the
 *                  photographs are two surfaces and either may be shown
 *                  without the other.
 *
 * Deriving the first from the others is how a company ends up labelling an
 * experience that never happened as a verified journey, so nothing here
 * does.
 */
class JourneyReview extends Model implements HasMedia
{
    /** @use HasFactory<JourneyReviewFactory> */
    use HasFactory;

    use InteractsWithMedia;

    /**
     * Photographs an administrator uploaded for a review they wrote
     * themselves — the case a booking cannot cover, because there is no
     * booking.
     *
     * On the private disk, exactly like a booking's own photographs. These
     * have no public URL and are reachable only through the gated endpoint
     * that checks the review's release state first: putting them on the
     * public disk would make every review photograph fetchable by counting
     * media ids upwards, which is the thing that endpoint exists to prevent.
     */
    public const ADMIN_PHOTO_COLLECTION = 'review_photos';

    /**
     * The customer's own content, written once at submission. Moderation
     * columns are deliberately absent: they are set by the moderation
     * actions with explicit assignment.
     */
    protected $fillable = [
        'journey_booking_id',
        'journey_id',
        'created_by_admin_id',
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
            'photos_public' => 'boolean',
            'photos_public_at' => 'datetime',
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

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ADMIN_PHOTO_COLLECTION)
            ->useDisk('local')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    /**
     * Every photograph this review may draw from: the booking's, when it has
     * one, plus any an administrator uploaded onto the review itself.
     *
     * @return Collection<int, Media>
     */
    public function availableMedia(): Collection
    {
        $booking = $this->booking;

        $fromBooking = $booking === null
            ? new Collection
            : new Collection($booking->photos()->all());

        return $fromBooking
            ->merge($this->getMedia(self::ADMIN_PHOTO_COLLECTION))
            ->values();
    }

    /** @return HasMany<JourneyReviewPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(JourneyReviewPhoto::class)->ordered();
    }

    /**
     * The photos the public may actually see: approved one by one by a
     * moderator, on a review whose photographs have been released to
     * Traveler Moments, and — where the photographs belong to a customer's
     * booking — only while that customer's publication consent stands.
     *
     * Note what is NOT in this condition: the review's own `status`. Words
     * and photographs are released separately, so a review whose comment is
     * hidden can still contribute its photographs, and vice versa.
     *
     * @return Collection<int, JourneyReviewPhoto>
     */
    public function publishablePhotos(): Collection
    {
        if (! $this->showsPhotosPublicly()) {
            return new Collection;
        }

        return $this->photos()->published()->with('media')->get();
    }

    /** @return BelongsTo<Admin, $this> */
    public function moderatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'moderated_by_admin_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function createdByAdmin(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    /**
     * Who wrote this: an administrator in the dashboard, or the customer on
     * their own review page. Recorded at creation rather than guessed from
     * a missing booking, because an administrator may write one up for a
     * real booking too.
     */
    public function isAdminAuthored(): bool
    {
        return $this->created_by_admin_id !== null;
    }

    public function isCustomerAuthored(): bool
    {
        return ! $this->isAdminAuthored();
    }

    /** Whether the words appear on the journey's Reviews tab. */
    public function isPublic(): bool
    {
        return $this->status->isPublic();
    }

    /**
     * Whether the photographs appear in Traveler Moments — the other half
     * of publication, and not the same decision as isPublic().
     *
     * Consent is part of it only for a review that belongs to a booking:
     * those photographs are of that customer's own holiday, and having them
     * is not permission to print them. An administrator's own marketing
     * photographs on a review they wrote have no customer to ask.
     */
    public function showsPhotosPublicly(): bool
    {
        if (! $this->photos_public) {
            return false;
        }

        return $this->journey_booking_id === null || $this->hasPhotoPublicationConsent();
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
     * The Traveler Moments collage: reviews whose photographs have been
     * released, that carry at least one individually approved photo.
     *
     * Deliberately NOT filtered by `status` — releasing the photographs is
     * its own decision, so a review whose words are hidden may still show
     * its pictures. Consent is required of a review that belongs to a
     * booking and is irrelevant to one an administrator wrote with their
     * own photographs, which is exactly the shape of the condition below.
     *
     * @param  Builder<JourneyReview>  $query
     */
    public function scopeWithPublicPhotos(Builder $query): void
    {
        $query->where('photos_public', true)
            ->where(fn (Builder $scoped) => $scoped
                ->whereNull('journey_booking_id')
                ->orWhereNotNull('photo_publication_consent_at'))
            ->whereHas('photos', fn (Builder $photos) => $photos->where('is_published', true));
    }
}
