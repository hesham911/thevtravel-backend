<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One of a booking's photos attached to its review.
 *
 * Three separate facts, never collapsed: the customer chose it, a moderator
 * chose it, and a moderator approved it for public display. Only the third
 * one puts a photograph in front of the public, and only while the review is
 * published and the customer has consented to publication.
 */
class JourneyReviewPhoto extends Model
{
    use HasFactory;

    protected $fillable = [
        'journey_review_id',
        'media_id',
        'selected_by_customer',
        'selected_by_admin',
        'is_published',
        'sort_order',
        'published_by_admin_id',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'selected_by_customer' => 'boolean',
            'selected_by_admin' => 'boolean',
            'is_published' => 'boolean',
            'sort_order' => 'integer',
            'published_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<JourneyReview, $this> */
    public function review(): BelongsTo
    {
        return $this->belongsTo(JourneyReview::class, 'journey_review_id');
    }

    /** @return BelongsTo<Media, $this> */
    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'media_id');
    }

    /** @return BelongsTo<Admin, $this> */
    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'published_by_admin_id');
    }

    /** @param  Builder<JourneyReviewPhoto>  $query */
    public function scopePublished(Builder $query): void
    {
        $query->where('is_published', true);
    }

    /** @param  Builder<JourneyReviewPhoto>  $query */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }
}
