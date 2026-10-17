<?php

namespace App\Models;

use App\Enums\SettingValueType;
use App\Services\Landing\LandingContentCache;
use App\Services\Localization\ArrayLocalizer;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Setting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
        'value_type',
        'group',
        'is_public',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'value_type' => SettingValueType::class,
            'is_public' => 'boolean',
        ];
    }

    /**
     * An image setting's stored path for a locale. Logos are stored as
     * bilingual {"en", "ar"} JSON like the text settings; a row still holding
     * the plain path it was saved with before the key became bilingual serves
     * every locale, and Arabic falls back to English while no Arabic image is
     * uploaded.
     */
    public function localizedImagePath(?string $locale = null): ?string
    {
        $decoded = json_decode((string) $this->value, true);

        $path = is_array($decoded)
            ? app(ArrayLocalizer::class)->localize(['value' => $decoded], $locale)['value']
            : $this->value;

        return is_string($path) && filled($path) ? $path : null;
    }

    /** The browser-usable URL of localizedImagePath(), or null when no image is set. */
    public function localizedImageUrl(?string $locale = null): ?string
    {
        $path = $this->localizedImagePath($locale);

        return $path === null ? null : Storage::disk('public')->url($path);
    }

    /** Public settings feed both the site-wide /settings endpoint and Contact's info block. */
    protected static function booted(): void
    {
        static::saved(function (): void {
            app(LandingContentCache::class)->flush('settings', 'contact');
        });

        static::deleted(function (): void {
            app(LandingContentCache::class)->flush('settings', 'contact');
        });
    }
}
