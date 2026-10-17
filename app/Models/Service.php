<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Services\Landing\LandingContentCache;
use Database\Factories\ServiceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

#[Translatable('title', 'description', 'features')]
class Service extends Model implements HasMedia
{
    /** @use HasFactory<ServiceFactory> */
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    /** Vector / icon / illustration representing the service in cards and visual blocks. */
    public const MEDIA_VECTOR = 'service_vector';

    /** Main photo of the service — the detail block on the Services page and any section needing a real image. */
    public const MEDIA_MAIN_IMAGE = 'service_image';

    /**
     * The original single "block image" collection. Kept registered so
     * existing uploads stay readable; the main-image slot falls back to it
     * until a dedicated main image is uploaded (see mainImage()).
     */
    public const MEDIA_LEGACY_IMAGE = 'image';

    protected $fillable = [
        'service_category_id',
        'title',
        'description',
        'features',
        'cta_link',
        'sort_order',
        'status',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    /** A subservice is nested inside its category, embedded on both Services and Home. */
    protected static function booted(): void
    {
        static::saved(function (): void {
            app(LandingContentCache::class)->flush('services', 'home');
        });

        static::deleted(function (): void {
            app(LandingContentCache::class)->flush('services', 'home');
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
     * the other. Pinned to the public disk for the same reason as
     * ServiceCategory: Filament's upload resolves its disk from the
     * registered collection and would otherwise fall back to FILESYSTEM_DISK
     * (the private `local` disk), leaving an admin-uploaded image with no
     * public URL.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::MEDIA_LEGACY_IMAGE)->useDisk('filament_public')->singleFile();
        $this->addMediaCollection(self::MEDIA_VECTOR)->useDisk('filament_public')->singleFile();
        $this->addMediaCollection(self::MEDIA_MAIN_IMAGE)->useDisk('filament_public')->singleFile();
    }

    public function vectorImage(): ?Media
    {
        return $this->getFirstMedia(self::MEDIA_VECTOR);
    }

    /**
     * The main image, falling back to the legacy `image` upload — which was
     * the service block's photo on the Services page, i.e. this slot and not
     * the vector — so services created before the split keep rendering until
     * an admin uploads the dedicated main image.
     */
    public function mainImage(): ?Media
    {
        return $this->getFirstMedia(self::MEDIA_MAIN_IMAGE) ?? $this->getFirstMedia(self::MEDIA_LEGACY_IMAGE);
    }

    /** True while the main image is still being served by the legacy `image` upload. */
    public function usesLegacyImageForMain(): bool
    {
        return ! $this->hasMedia(self::MEDIA_MAIN_IMAGE) && $this->hasMedia(self::MEDIA_LEGACY_IMAGE);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class, 'service_category_id');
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
}
