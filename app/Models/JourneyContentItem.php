<?php

namespace App\Models;

use App\Enums\JourneyContentGroup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

/**
 * One card in one of a journey's four ordered lists — a feature, an
 * itinerary stop, an included entry or a good-to-know entry. `group` says
 * which list; `time_label` is the itinerary stop's "07:00" and is unused by
 * the other three.
 *
 * Title and description are translatable; the icon slug and the ordering
 * are shared and stored once.
 */
#[Translatable('title', 'description')]
class JourneyContentItem extends Model
{
    use HasFactory, HasTranslations;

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
