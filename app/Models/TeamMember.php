<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Services\Landing\LandingContentCache;
use Database\Factories\TeamMemberFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

#[Translatable('name', 'role')]
class TeamMember extends Model implements HasMedia
{
    /** @use HasFactory<TeamMemberFactory> */
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'name',
        'role',
        'social_links',
        'sort_order',
        'status',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'social_links' => 'array',
            'status' => ContentStatus::class,
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (): void {
            app(LandingContentCache::class)->flush('about-us');
        });

        static::deleted(function (): void {
            app(LandingContentCache::class)->flush('about-us');
        });
    }

    /**
     * The name for the current application locale, with spatie/translatable's
     * fallback to English when that locale has no name; `name` itself stays
     * the raw {"en","ar"} attribute the dashboard edits.
     */
    public function getDisplayNameAttribute(): string
    {
        return $this->getTranslation('name', app()->getLocale());
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('photo')->useDisk('filament_public')->singleFile();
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
