<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a journey's "You might also like" list.
 *
 * The journey_related rows are a model of their own rather than a bare
 * pivot so the admin can edit them as an ordered, reorderable list — a
 * many-to-many selection would lose the order the admin arranged.
 */
class JourneyRelatedLink extends Model
{
    use HasFactory;

    protected $table = 'journey_related';

    protected $fillable = [
        'journey_id',
        'related_journey_id',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class, 'journey_id');
    }

    public function relatedJourney(): BelongsTo
    {
        return $this->belongsTo(Journey::class, 'related_journey_id');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }
}
