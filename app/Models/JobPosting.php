<?php

namespace App\Models;

use App\Enums\EmploymentType;
use App\Enums\JobStatus;
use App\Enums\WorkType;
use App\Support\Seo\MetaDescription;
use Database\Factories\JobPostingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

#[Translatable('title', 'location', 'company_about', 'description', 'min_qualifications', 'preferred_qualifications', 'meta_title', 'meta_description')]
class JobPosting extends Model
{
    /** @use HasFactory<JobPostingFactory> */
    use HasFactory, HasTranslations, SoftDeletes;

    protected $fillable = [
        'title',
        'slug',
        'location',
        'work_type',
        'employment_type',
        'company_about',
        'description',
        'min_qualifications',
        'preferred_qualifications',
        'meta_title',
        'meta_description',
        'status',
        'posted_at',
        'sort_order',
        'created_by_admin_id',
        'updated_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'work_type' => WorkType::class,
            'employment_type' => EmploymentType::class,
            'status' => JobStatus::class,
            'posted_at' => 'datetime',
            'sort_order' => 'integer',
        ];
    }

    public function applications(): HasMany
    {
        return $this->hasMany(JobApplication::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }

    /**
     * The <title> for this posting's public detail page: the admin-entered
     * meta_title override when one exists for the locale, otherwise the job
     * title itself. Overrides are read without Spatie's locale fallback: a
     * blank Arabic override must fall back to the Arabic title, not to the
     * English override. Blank never leaks through as an empty string.
     */
    public function resolvedMetaTitle(?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        $override = $this->getTranslation('meta_title', $locale, false);

        if (filled($override)) {
            return $override;
        }

        $title = $this->getTranslation('title', $locale);

        return filled($title) ? $title : null;
    }

    /**
     * The meta description for the detail page: the admin-entered override
     * when present, otherwise a stripped, truncated cut of the existing
     * description — deterministic, no generated copy.
     */
    public function resolvedMetaDescription(?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();
        $override = $this->getTranslation('meta_description', $locale, false);

        if (filled($override)) {
            return $override;
        }

        return MetaDescription::fromText($this->getTranslation('description', $locale));
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', JobStatus::Open);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByDesc('posted_at')->orderBy('sort_order');
    }
}
