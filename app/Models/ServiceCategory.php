<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Services\Landing\LandingContentCache;
use Database\Factories\ServiceCategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

#[Translatable('name')]
class ServiceCategory extends Model implements HasMedia
{
    /** @use HasFactory<ServiceCategoryFactory> */
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    /** The category's slide image in the Home HERO slider (top of the Home page). */
    public const MEDIA_HERO_IMAGE = 'service_category_hero_image';

    /** The vector / illustration that IS the category card visual — Home "Our Services" and the Services page cards. */
    public const MEDIA_VECTOR = 'service_category_vector';

    /**
     * The original single image upload. Kept registered so existing uploads
     * stay readable; it was a photo the hero slider rendered, so the hero
     * slot falls back to it until a dedicated hero image is uploaded (see
     * heroImage()). It was never a vector, so no other slot reads it.
     */
    public const MEDIA_LEGACY_IMAGE = 'image';

    protected $fillable = [
        'key',
        'name',
        'sort_order',
        'status',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    /**
     * A category is embedded in the dedicated Services endpoint, Home's
     * hero_slider/services.categories, and the settings endpoint's
     * footer.solutions links.
     */
    protected static function booted(): void
    {
        static::saved(function (): void {
            app(LandingContentCache::class)->flush('services', 'home', 'settings');
        });

        static::deleted(function (): void {
            app(LandingContentCache::class)->flush('services', 'home', 'settings');
        });
    }

    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * One collection per visual slot, so replacing one image never touches
     * the others. All pinned to the public disk: Filament's upload resolves
     * its disk from the registered collection and would otherwise fall back
     * to FILESYSTEM_DISK (the private `local` disk), leaving an
     * admin-uploaded image with no public URL.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::MEDIA_LEGACY_IMAGE)->useDisk('filament_public')->singleFile();
        $this->addMediaCollection(self::MEDIA_HERO_IMAGE)->useDisk('filament_public')->singleFile();
        $this->addMediaCollection(self::MEDIA_VECTOR)->useDisk('filament_public')->singleFile();
    }

    /**
     * The Home hero slide image, falling back to the legacy `image` upload —
     * the image the hero slider already rendered before the slot split — so
     * categories created before it keep their slide until an admin uploads
     * the dedicated hero image.
     */
    public function heroImage(): ?Media
    {
        return $this->getFirstMedia(self::MEDIA_HERO_IMAGE) ?? $this->getFirstMedia(self::MEDIA_LEGACY_IMAGE);
    }

    /** No fallback: the legacy `image` was a slide photo, never a vector. */
    public function vectorImage(): ?Media
    {
        return $this->getFirstMedia(self::MEDIA_VECTOR);
    }

    /** True while the hero slide is still being served by the legacy `image` upload. */
    public function usesLegacyImageForHero(): bool
    {
        return ! $this->hasMedia(self::MEDIA_HERO_IMAGE) && $this->hasMedia(self::MEDIA_LEGACY_IMAGE);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', ContentStatus::Published);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The footer's "Solution" column: published categories as {label, url},
     * name resolved for the current locale and url pointing at the category's
     * filter on the Services page — kept here so the footer never drifts
     * from the Services page's own category keys.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function footerLinks(): array
    {
        return static::published()->ordered()->get()
            ->map(fn (self $category): array => [
                'label' => $category->getTranslation('name', app()->getLocale()),
                'url' => "/services?category_key={$category->key}",
            ])
            ->all();
    }
}
