<?php

namespace App\Models;

use App\Enums\ContentStatus;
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

/**
 * A place journeys happen in — "Luxor", "Aswan", "Hurghada".
 *
 * Exists so the catalogue's destination filter and the home page's
 * destination cards read from one row rather than from a string repeated
 * on every journey: renaming Luxor renames it everywhere, and the filter
 * matches on a stable slug instead of on translated text.
 *
 * Deliberately NOT a landing page: a destination has no page of its own,
 * no SEO fields and no body copy. Its card links to /journeys filtered by
 * its slug.
 */
#[Translatable('name', 'image_alt')]
class Destination extends Model implements HasMedia
{
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'slug',
        'name',
        'image_alt',
        'is_featured_on_home',
        'home_sort_order',
        'sort_order',
        'status',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => ContentStatus::class,
            'is_featured_on_home' => 'boolean',
            'home_sort_order' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /** The photo on the home page's "Popular destinations" card. */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('image')->useDisk('filament_public')->singleFile();
    }

    public function journeys(): HasMany
    {
        return $this->hasMany(Journey::class);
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

    /** The home page's cards, in the order an admin arranged them. */
    public function scopeFeaturedOnHome(Builder $query): Builder
    {
        return $query->where('is_featured_on_home', true)
            ->orderBy('home_sort_order')
            ->orderBy('id');
    }
}
