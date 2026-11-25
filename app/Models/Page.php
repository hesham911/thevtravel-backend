<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Services\Landing\LandingContentCache;
use App\Support\Localization\PublicLocales;
use App\Support\Seo\LocalizedSeo;
use App\Support\Seo\SitemapContents;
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
        static::saved(function (Page $page): void {
            SitemapContents::forget();
            if ($page->isLegalPage()) {
                app(LandingContentCache::class)->flush($page->key);
            }
        });
        static::deleted(fn () => SitemapContents::forget());
        static::restored(fn () => SitemapContents::forget());

        static::saving(function (Page $page): void {
            if ($page->status === ContentStatus::Published && $page->published_at === null) {
                $page->published_at = now();
            }
        });
    }

    public function isLegalPage(): bool
    {
        return in_array($this->key, ['privacy-policy', 'terms-and-conditions'], true);
    }

    public function legalContentHash(): string
    {
        $sections = $this->sections()->orderBy('id')->get()->map(fn (PageSection $section): array => [
            $section->getAttributes(), $section->items()->orderBy('id')->get()->map->getAttributes()->all(),
        ])->all();

        return hash('sha256', json_encode($sections, JSON_THROW_ON_ERROR));
    }

    public function hasApprovedLegalContent(): bool
    {
        return ! $this->isLegalPage() || ($this->legal_approved_hash !== null
            && hash_equals($this->legal_approved_hash, $this->legalContentHash()));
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

    /** @return HasMany<PageSection, $this> */
    public function sections(): HasMany
    {
        return $this->hasMany(PageSection::class, 'page_id');
    }

    public function scopeByKey(Builder $query, string $key): Builder
    {
        return $query->where('key', $key);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', ContentStatus::Published)
            ->where(fn (Builder $q) => $q->whereNotIn('key', ['privacy-policy', 'terms-and-conditions'])->orWhereNotNull('legal_approved_hash'));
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
    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeSitemapEligible(Builder $query): Builder
    {
        return $query->published()
            ->where('is_indexable', true)
            ->where('include_in_sitemap', true)
            ->where(fn (Builder $q) => $q->whereNotNull('public_path')->orWhereNotNull('canonical_url'));
    }

    public function resolvedPublicUrl(?string $locale = null): ?string
    {
        return LocalizedSeo::canonical($this, $locale ?? app()->getLocale());
    }

    /** @return array<string, string> */
    public function alternateUrls(): array
    {
        return LocalizedSeo::alternates($this);
    }

    public function singlePublicUrl(): ?string
    {
        return $this->resolvedPublicUrl(PublicLocales::default());
    }
}
