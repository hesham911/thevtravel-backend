<?php

namespace App\Models;

use App\Enums\ContentStatus;
use App\Support\Media\ContentIcon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\Translatable\Attributes\Translatable;
use Spatie\Translatable\HasTranslations;

/**
 * A filter chip on the FAQ page.
 *
 * Its mark is artwork an admin uploads (the `icon_image` /
 * `icon_image_dark` collections below) and nothing else. The legacy `icon`
 * slug column is kept so the seeders can tell which committed SVG stands
 * for a chip written before the uploads existed; the frontend draws the
 * uploaded file alone.
 */
#[Translatable('name', 'description')]
class FaqCategory extends Model implements HasMedia
{
    use HasFactory, HasTranslations, InteractsWithMedia, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'icon',
        'description',
        'status',
        'sort_order',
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

    /** The questions filed under this category — see Faq::categories(). */
    public function faqs(): BelongsToMany
    {
        return $this->belongsToMany(Faq::class, 'faq_faq_category');
    }
}
