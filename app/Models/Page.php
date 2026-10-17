<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Support\Localization\PublicLocales;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

#[Translatable('meta_title', 'meta_description', 'public_path')]
class Page extends Model implements HasMedia
{
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'key',
        'label',
        'meta_title',
        'meta_description',
        'public_path',
        'canonical_url',
        'is_indexable',
        'include_in_sitemap',
        'status',
        'published_at',
        'sort_order',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'sort_order' => 'integer',
            'published_at' => 'datetime',
            'is_indexable' => 'boolean',
            'include_in_sitemap' => 'boolean',
        ];
    }

    /**
     * Stamps the first moment a page became public and never moves it again.
     *
     * This lives in a model hook rather than a domain service because pages
     * have no status-transition service — status is persisted directly by
     * the seeder and by Filament, so the model is the only place every write
     * path passes through. Setting it only when it is still null means a
     * later edit, an unpublish, or a re-publish all keep the original date;
     * unpublishing deliberately does not clear it, so no publication date is
     * ever fabricated or lost.
     */
    protected static function booted(): void
    {
        static::saving(function (Page $page): void {
            if ($page->status === ContentStatus::Published && $page->published_at === null) {
                $page->published_at = now();
            }
        });
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('images')->useDisk('filament_public');
        $this->addMediaCollection('banner')->useDisk('filament_public')->singleFile();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(PageSection::class, 'page_id');
    }

    public function scopeByKey(Builder $query, string $key): Builder
    {
        return $query->where('key', $key);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', ContentStatus::Published);
    }

    /**
     * Pages a crawler may legitimately be pointed at.
     *
     * Publication is decided by the existing status rule (scopePublished)
     * rather than by published_at: status is what every write path sets, and
     * published_at is only the stamp of when that first happened. Soft
     * deleted rows are excluded by the model's own global scope, so this
     * scope does not restate it.
     *
     * The last clause keeps out pages that are marked eligible but have
     * nowhere to point a <loc> at yet — a page with neither a public path
     * nor a canonical override cannot be listed.
     */
    public function scopeSitemapEligible(Builder $query): Builder
    {
        return $query->published()
            ->where('is_indexable', true)
            ->where('include_in_sitemap', true)
            ->where(fn (Builder $q) => $q->whereNotNull('public_path')->orWhereNotNull('canonical_url'));
    }

    /**
     * The absolute public URL this page should claim as canonical in the
     * given (or current) locale, or null when it has none.
     *
     * A manually entered canonical_url always wins — it is an explicit
     * override and is not per-locale. Otherwise the URL is built from the
     * locale's public_path against the configured public base URL. Null is
     * returned rather than a guessed path: the frontend owns its routing, so
     * inventing /{key} here would publish a canonical URL that may 404.
     */
    public function resolvedPublicUrl(?string $locale = null): ?string
    {
        if (filled($this->canonical_url)) {
            return $this->canonical_url;
        }

        $path = $this->getTranslation('public_path', $locale ?? app()->getLocale(), false);

        return filled($path) ? self::absolutePublicUrl($path) : null;
    }

    /**
     * Locale => absolute URL for every supported locale this page has a
     * public path for, for hreflang alternates.
     *
     * Driven by PublicLocales, not by whatever locale keys happen to sit in
     * the JSON column, so a stale or mistyped key can never be advertised as
     * an alternate. Locales with no path are omitted — an alternate the site
     * cannot serve is worse than none.
     *
     * @return array<string, string>
     */
    public function alternateUrls(): array
    {
        $paths = $this->getTranslations('public_path');

        $urls = [];

        foreach (PublicLocales::all() as $locale) {
            $path = $paths[$locale] ?? null;

            if (filled($path)) {
                $urls[$locale] = self::absolutePublicUrl($path);
            }
        }

        return $urls;
    }

    /** Joins a stored path onto the public base URL without ever doubling the separator. */
    private static function absolutePublicUrl(string $path): string
    {
        return rtrim((string) config('seo.public_base_url'), '/').'/'.ltrim($path, '/');
    }
}
