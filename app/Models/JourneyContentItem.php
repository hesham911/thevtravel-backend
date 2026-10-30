<?php

namespace App\Models;

use App\Enums\JourneyContentGroup;
use App\Support\Media\ContentIcon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

/**
 * One card in one of a journey's four ordered lists — a feature, an
 * itinerary stop, an included entry or a good-to-know entry. `group` says
 * which list; `time_label` is the itinerary stop's "07:00" and is unused by
 * the other three.
 *
 * Title and description are translatable; the card's icon and the ordering
 * are shared and stored once. The icon is artwork an admin uploads — the
 * `icon_image` / `icon_image_dark` collections below — and nothing else. The
 * legacy `icon` slug column is kept so the seeders can tell which committed
 * SVG stands for a card written before the uploads existed; the frontend
 * draws the uploaded file alone.
 */
#[Translatable('title', 'description')]
class JourneyContentItem extends Model implements HasMedia
{
    use HasFactory, HasTranslations, InteractsWithMedia;

    protected $fillable = [
        'journey_id',
        'group',
        'icon',
        'time_label',
        'title',
        'description',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'group' => JourneyContentGroup::class,
            'sort_order' => 'integer',
        ];
    }

    /**
     * The card's icon, as two separate single-file collections: `icon_image`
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

    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class);
    }

    public function scopeOfGroup(Builder $query, JourneyContentGroup $group): Builder
    {
        return $query->where('group', $group);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
