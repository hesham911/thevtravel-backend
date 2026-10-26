<?php

namespace App\Models;

use App\Enums\ContentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

#[Translatable('question', 'answer')]
class Faq extends Model
{
    use HasFactory, HasTranslations, SoftDeletes;

    protected $fillable = [
        'slug',
        'question',
        'answer',
        'status',
        'sort_order',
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
     * The categories this question is filed under.
     *
     * A question may answer more than one of the published FAQ page's
     * filter chips, so this is the only place that says which chips it
     * appears under. Ordered the way the chips themselves are, so a
     * question's categories read in the same order wherever they are shown.
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(FaqCategory::class, 'faq_faq_category')
            ->orderBy('faq_categories.sort_order')
            ->orderBy('faq_categories.id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'created_by_admin_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'updated_by_admin_id');
    }
}
