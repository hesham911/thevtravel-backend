<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Support\Media\ContentIcon;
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
 * What a journey is about — "Culture & History", "Red Sea & Snorkeling".
 *
 * One of the two things the catalogue filters on, which is the whole
 * reason it is a row rather than a string: the filter chips are these rows,
 * in this order, with these icons, and a journey belongs to exactly one.
 *
 * The chip's mark is artwork an admin uploads — the `icon_image` /
 * `icon_image_dark` collections below — and nothing else. The legacy `icon`
 * slug column is kept so the seeders can tell which committed SVG stands
 * for a chip written before the uploads existed; the frontend draws the
 * uploaded file alone.
 */
#[Translatable('name')]
class Interest extends Model implements HasMedia
{
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'slug',
        'name',
        'icon',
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
        ];
    }

    /**
     * The chip's icon, as two separate single-file collections: `icon_image`
     * is the light-theme artwork an admin uploads and `icon_image_dark` its
     * optional dark-theme counterpart. Separate collections so replacing or
     * clearing one never touches the other, and the dark one stays optional
     * — a mark that reads in either theme needs one file, not two.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(ContentIcon::LIGHT_COLLECTION)->useDisk('filament_public')->singleFile();
        $this->addMediaCollection(ContentIcon::DARK_COLLECTION)->useDisk('filament_public')->singleFile();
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
}
