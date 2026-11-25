<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Services\Landing\LandingContentCache;
use App\Support\Seo\SitemapContents;
use Database\Factories\PageSectionItemFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

/**
 * A generic, translatable, image-carrying "card" belonging to a PageSection —
 * e.g. one hero slide, one client logo, one working-process step, one stat.
 * Exists because PageSection's own Repeater fields can't give each row its
 * own media collection (see the "landing" build plan for why).
 *
 * `data` is the row's structured extra content (bilingual {en, ar} leaves,
 * same convention as PageSection::$data) for sections whose cards need more
 * than the generic columns — e.g. a working-process step's `subtitle`,
 * `points_label` and `points[]`. Which keys a section's rows carry is
 * declared per section by ContentSectionDefinition::$itemFields.
 */
#[Translatable('title', 'description')]
class PageSectionItem extends Model implements HasMedia
{
    /** @use HasFactory<PageSectionItemFactory> */
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'page_section_id',
        'title',
        'description',
        'icon',
        'link',
        'data',
        'sort_order',
        'status',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'sort_order' => 'integer',
            'data' => 'array',
        ];
    }

    /**
     * `image` is the row's main artwork (logo, illustration…); `icon_image`
     * is a separate small icon for sections whose rows need both (the Home
     * working-process step's clickable tab icon vs. its content illustration
     * — see ContentItemFields::ICON_IMAGE), with `icon_image_active` holding
     * that icon's active/selected state for sections that also declare
     * ContentItemFields::ICON_IMAGE_ACTIVE; `background_image` is the large
     * slide background for slider rows, behind which `image` is the small
     * foreground visual (ContentItemFields::BACKGROUND_IMAGE). Each is its
     * own collection so replacing one never touches the others.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('image')->useDisk('filament_public')->singleFile();
        $this->addMediaCollection('icon_image')->useDisk('filament_public')->singleFile();
        $this->addMediaCollection('icon_image_active')->useDisk('filament_public')->singleFile();
        $this->addMediaCollection('icon_image_dark')->useDisk('filament_public')->singleFile();
        $this->addMediaCollection('background_image')->useDisk('filament_public')->singleFile();
    }

    /** Same cache dependency as PageSection — an item's content is embedded in its parent section's page response. */
    protected static function booted(): void
    {
        static::saved(function (PageSectionItem $item): void {
            $item->flushLandingCache();
        });

        static::deleted(function (PageSectionItem $item): void {
            $item->flushLandingCache();
        });
    }

    private function flushLandingCache(): void
    {
        Page::query()->whereKey($this->pageSection?->page_id)->whereIn('key', ['privacy-policy', 'terms-and-conditions'])->update(['legal_approved_hash' => null]);
        SitemapContents::forget();
        $endpoint = PageSection::endpointForPageKey($this->pageSection?->page?->key);

        if ($endpoint !== null) {
            app(LandingContentCache::class)->flush($endpoint);
        }
    }

    public function pageSection(): BelongsTo
    {
        return $this->belongsTo(PageSection::class);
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
