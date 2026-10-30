<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Services\Landing\LandingContentCache;
use Database\Factories\TestimonialFactory;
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
 * RETIRED. Kept for its data, not for its behaviour.
 *
 * Journey Reviews are the single source of customer reviews — one table,
 * one moderation path, one public contract (see JourneyReview). This model
 * backed a second, older one: a Testimonials module in the dashboard and a
 * `testimonials` key on the home endpoint. Both are gone.
 *
 * What remains and why:
 *
 *   the table and its rows  nothing is deleted. The records that existed
 *                           are still here, with their avatar media, should
 *                           anyone want to read or migrate them later.
 *   the morph map entry     `testimonial` still resolves, because media
 *                           rows name it as their model_type. Removing it
 *                           would orphan those files.
 *
 * Nothing reads this model any more. Do not add a new reader: a second
 * review source is the thing retiring it was meant to prevent. If the old
 * content is wanted on the site, bring it across as JourneyReviews.
 */
#[Translatable('author_role', 'review')]
class Testimonial extends Model implements HasMedia
{
    /** @use HasFactory<TestimonialFactory> */
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'author_name',
        'author_role',
        'review',
        'rating',
        'sort_order',
        'status',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'status' => ContentStatus::class,
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (): void {
            app(LandingContentCache::class)->flush('home');
        });

        static::deleted(function (): void {
            app(LandingContentCache::class)->flush('home');
        });
    }

    /** Pinned to the public disk so the avatar URL is browser-reachable from the public API. */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')->useDisk('filament_public')->singleFile();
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
