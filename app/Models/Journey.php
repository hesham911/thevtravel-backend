<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Enums\JourneyContentGroup;
use App\Http\Controllers\SitemapController;
use App\Support\Journeys\GuideLanguages;
use App\Support\Pricing\AgeBandPricing;
use App\Support\Seo\LocalizedSeo;
use App\Support\Transportation\Money;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

/**
 * One private journey: the record behind a catalogue card, a
 * /journeys/{slug} detail page and a home-page feature.
 *
 * What belongs here is what the journey itself is — its title, where it
 * goes, how long it takes, what it costs, what it includes, its photos.
 * The copy around it on a page (the /journeys hero, the home page's
 * section headings) is editorial and lives in Website Content; the labels
 * on the buttons and tabs are interface text and live in the frontend's
 * own translations.
 *
 * Pricing is one number — `base_adult_price`. What a child or an infant
 * pays is policy, derived by AgeBandPricing, never a second stored price.
 *
 * A journey carries no rating and no review counter: reviews are a module
 * of their own and do not exist yet, so the site shows an empty state
 * rather than a number nothing produced.
 */
#[Translatable(
    'title',
    'short_description',
    'location_label',
    'duration_label',
    'group_label',
    'badge',
    'image_alt',
    'overview',
    'itinerary_heading',
    'itinerary_intro',
    'itinerary_media_title',
    'included_heading',
    'included_intro',
    'gallery_intro',
    'good_to_know_heading',
    'good_to_know_intro',
    'meta_title',
    'meta_description',
)]
class Journey extends Model implements HasMedia
{
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'slug',
        'destination_id',
        'interest_id',
        'country_code',
        'base_adult_price',
        'currency',
        'guide_languages',
        'tags',
        'image_position',
        'itinerary_video_url',
        'is_featured',
        'featured_sort_order',
        'sort_order',
        'status',
        'published_at',
        'title',
        'short_description',
        'location_label',
        'duration_label',
        'group_label',
        'badge',
        'image_alt',
        'overview',
        'itinerary_heading',
        'itinerary_intro',
        'itinerary_media_title',
        'included_heading',
        'included_intro',
        'gallery_intro',
        'good_to_know_heading',
        'good_to_know_intro',
        'meta_title',
        'meta_description',
        'canonical_url',
        'is_indexable',
        'include_in_sitemap',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'published_at' => 'datetime',
            'guide_languages' => 'array',
            'tags' => 'array',
            'is_featured' => 'boolean',
            'is_indexable' => 'boolean',
            'include_in_sitemap' => 'boolean',
            'featured_sort_order' => 'integer',
            'sort_order' => 'integer',
            // Deliberately NOT cast to float: the price is read as a decimal
            // string so AgeBandPricing can do exact decimal arithmetic on it.
            'base_adult_price' => 'string',
        ];
    }

    /**
     * Same rule as Page: stamp the first moment the journey went public and
     * never move it again, so unpublishing and republishing keeps the
     * original date rather than inventing a new one.
     *
     * Each journey is its own <loc> in sitemap.xml, so any write drops the
     * generated sitemap — otherwise a journey published today would not be
     * listed until the cache expired on its own.
     */
    protected static function booted(): void
    {
        static::saving(function (Journey $journey): void {
            if ($journey->status === ContentStatus::Published && $journey->published_at === null) {
                $journey->published_at = now();
            }

            // The business prices, books, collects and settles in one
            // currency. The dashboard's select offers only USD, but a
            // select is a frontend default and this is the rule: a write
            // that carries anything else is refused here, whatever asked
            // for it.
            //
            // Refused, never corrected. Rewriting the code on a row would
            // leave its number unchanged and its meaning different — a
            // 3 200 priced in something else silently becoming 3 200 US
            // dollars — which is precisely the mistake this guard exists
            // to prevent. A row that somehow holds another code is left
            // exactly as it is until someone decides what it should say.
            if ($journey->isDirty('currency') && strtoupper((string) $journey->currency) !== Money::CURRENCY) {
                throw new DomainException(__('admin.journeys.error_currency_not_usd', [
                    'currency' => (string) $journey->currency,
                ]));
            }
        });

        static::saved(fn () => Cache::forget(SitemapController::SITEMAP_CACHE_KEY));
        static::deleted(fn () => Cache::forget(SitemapController::SITEMAP_CACHE_KEY));
        static::restored(fn () => Cache::forget(SitemapController::SITEMAP_CACHE_KEY));
    }

    /**
     * `cover` is the card thumbnail and the detail hero — one image, used
     * in both places, exactly as the frontend does today.
     * `itinerary_poster` is the still shown in place of the itinerary video
     * until it plays; it is independent, so replacing one never touches the
     * other. Gallery photos are rows of their own (JourneyGalleryImage).
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('cover')->useDisk('filament_public')->singleFile();
        $this->addMediaCollection('itinerary_poster')->useDisk('filament_public')->singleFile();
    }

    /** @return BelongsTo<Destination, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(Destination::class);
    }

    /** @return BelongsTo<Interest, $this> */
    public function interest(): BelongsTo
    {
        return $this->belongsTo(Interest::class);
    }

    /** @return HasMany<JourneyContentItem, $this> */
    public function contentItems(): HasMany
    {
        return $this->hasMany(JourneyContentItem::class);
    }

    /**
     * Every review written about this journey, whatever its moderation state.
     *
     * @return HasMany<JourneyReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(JourneyReview::class);
    }

    /**
     * The reviews the public may see. Everything served to a visitor — the
     * reviews tab, the rating summary, Traveler Moments — reads this
     * relation, so a pending or rejected review cannot reach a page through
     * a forgotten filter.
     */
    /** @return HasMany<JourneyReview, $this> */
    public function publishedReviews(): HasMany
    {
        return $this->reviews()->published()->latest('published_at');
    }

    /** Bookings made for this journey. */
    public function bookings(): HasMany
    {
        return $this->hasMany(JourneyBooking::class);
    }

    public function features(): HasMany
    {
        return $this->contentItemsOfGroup(JourneyContentGroup::Feature);
    }

    public function itineraryStops(): HasMany
    {
        return $this->contentItemsOfGroup(JourneyContentGroup::ItineraryStop);
    }

    public function includedItems(): HasMany
    {
        return $this->contentItemsOfGroup(JourneyContentGroup::Included);
    }

    public function goodToKnowItems(): HasMany
    {
        return $this->contentItemsOfGroup(JourneyContentGroup::GoodToKnow);
    }

    /**
     * One list's rows, in display order. Each list is its own Filament
     * repeater over its own relation, so the admin never sees a "group"
     * field; the repeater stamps the group on rows it creates (see
     * JourneyContentRepeater).
     */
    private function contentItemsOfGroup(JourneyContentGroup $group): HasMany
    {
        return $this->hasMany(JourneyContentItem::class)
            ->where('group', $group)
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function galleryImages(): HasMany
    {
        return $this->hasMany(JourneyGalleryImage::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The editable rows behind "You might also like" — one per chosen
     * journey, in the order the admin arranged them.
     */
    public function relatedLinks(): HasMany
    {
        return $this->hasMany(JourneyRelatedLink::class, 'journey_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * "You might also like", read as journeys. One-directional and ordered
     * by the admin — A listing B does not make B list A.
     */
    public function relatedJourneys(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'journey_related', 'journey_id', 'related_journey_id')
            ->withPivot(['sort_order'])
            ->withTimestamps()
            ->orderBy('journey_related.sort_order')
            ->orderBy('journey_related.id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    /**
     * Whether this journey's stored price is in the one currency the
     * application books in.
     *
     * A row that is not is neither converted nor read as dollars: the
     * public API serves it as unpriced and the booking module refuses to
     * quote it, until somebody decides what the number was meant to say.
     */
    public function isPricedInLedgerCurrency(): bool
    {
        return strtoupper((string) ($this->currency ?: Money::CURRENCY)) === Money::CURRENCY;
    }

    // ── Scopes ────────────────────────────────────────────────────────────

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', ContentStatus::Published);
    }

    /** The catalogue's default order, and the tie-breaker for every other one. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function scopeFeatured(Builder $query): Builder
    {
        return $query->where('is_featured', true)
            ->orderBy('featured_sort_order')
            ->orderBy('id');
    }

    /** Same contract as Page::scopeSitemapEligible — published, indexable, listed. */
    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeSitemapEligible(Builder $query): Builder
    {
        return $query->published()
            ->where('is_indexable', true)
            ->where('include_in_sitemap', true);
    }

    // ── Derived values ────────────────────────────────────────────────────

    /**
     * Whether this journey has any of the detail sections the tabbed layout
     * is built around.
     *
     * The frontend's fixtures called the opposite of this `catalogOnly`: a
     * record that exists in the catalogue but has no itinerary, inclusions
     * or practical information written for it yet. It is a description of
     * how complete the content is, NOT a second publication state — a
     * journey is draft or published, and nothing else.
     */
    public function hasDetailContent(): bool
    {
        return $this->features->isNotEmpty()
            || $this->itineraryStops->isNotEmpty()
            || $this->includedItems->isNotEmpty()
            || $this->goodToKnowItems->isNotEmpty()
            || $this->galleryImages->isNotEmpty();
    }

    /**
     * The whole age-band policy priced against this journey's adult price,
     * so a consumer never has to restate the bands. Null prices stay null:
     * a journey with no price shows "Price on request".
     *
     * @return list<array{band: string, min_age: int, max_age: int|null, multiplier: string, price: ?string}>
     */
    public function pricedAgeBands(): array
    {
        return AgeBandPricing::pricedBands($this->base_adult_price);
    }

    /** @return list<array{code: string, name: string}> */
    public function resolvedGuideLanguages(?string $displayLocale = null): array
    {
        return GuideLanguages::resolve($this->guide_languages, $displayLocale);
    }

    /**
     * The journey's chips, resolved to the given locale. Stored as an
     * ordered list of {locale: value} maps, so a tag an admin has not
     * translated falls back to English rather than disappearing.
     *
     * @return list<string>
     */
    public function resolvedTags(?string $locale = null): array
    {
        $locale ??= app()->getLocale();
        $fallback = config('app.fallback_locale', 'en');

        $tags = [];

        foreach (is_array($this->tags) ? $this->tags : [] as $tag) {
            if (is_string($tag)) {
                $value = $tag;
            } elseif (is_array($tag)) {
                $value = $tag[$locale] ?? $tag[$fallback] ?? collect($tag)->first(fn ($v) => filled($v));
            } else {
                continue;
            }

            if (filled($value)) {
                $tags[] = (string) $value;
            }
        }

        return $tags;
    }

    /** The absolute public URL of this journey's detail page, for SEO and the sitemap. */
    public function resolvedPublicUrl(?string $locale = null): ?string
    {
        return LocalizedSeo::canonical($this, $locale ?? app()->getLocale());
    }

    /** @return array<string, string> */
    public function alternateUrls(): array
    {
        return LocalizedSeo::alternates($this);
    }

    /**
     * Every journey a given set already has loaded, keyed for serialization
     * without an N+1 — used by the listing, which needs each card's
     * destination, interest, cover and tags.
     *
     * @param  Builder<Journey>  $query
     * @return Builder<Journey>
     */
    public function scopeWithCardRelations(Builder $query): Builder
    {
        // `interest.media` because the card names its interest and the chip's
        // mark is uploaded artwork on that row — without it, a page of cards
        // asks for one interest's media per card.
        return $query->with(['destination', 'interest', 'interest.media', 'media']);
    }

    /** @return Collection<int, JourneyContentItem> */
    public function contentItemsFor(JourneyContentGroup $group): Collection
    {
        return $this->contentItems
            ->where('group', $group)
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values();
    }
}
