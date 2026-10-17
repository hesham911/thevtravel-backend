<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\SettingResource;
use App\Models\Setting;
use App\Services\Landing\LandingContentCache;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Site-wide chrome (logo, copyright, social links, footer copy) needed on
 * every page's header/footer — kept separate from Home/AboutUs/etc. so the frontend has
 * one stable place to fetch it instead of duplicating it into every page
 * response.
 */
class SiteSettingsController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly LandingContentCache $cache) {}

    public function __invoke(): JsonResponse
    {
        $data = $this->cache->remember('settings', function (): array {
            $rows = Setting::query()
                ->where('is_public', true)
                ->get();

            $settings = $rows->pluck('value', 'key');

            // The copyright is bilingual {"en","ar"} JSON (or a plain string
            // on a row not yet re-saved from the Settings page); resolve it
            // for the request locale the same way the `footer` block is.
            $copyright = $rows->firstWhere('key', 'footer_copyright');

            return [
                'site_name' => $settings->get('site_name'),
                // The logo is bilingual like the copyright below: one URL for
                // the request locale, Arabic falling back to English.
                'site_logo_url' => $rows->firstWhere('key', 'site_logo')?->localizedImageUrl(),
                'footer_copyright' => $copyright instanceof Setting
                    ? (new SettingResource($copyright))->toArray(request())['value']
                    : null,
                'social' => $settings
                    ->filter(fn ($value, $key) => str_starts_with($key, 'social_'))
                    ->mapWithKeys(fn ($value, $key) => [Str::after($key, 'social_') => $value ?: null])
                    ->all(),
                // The whole footer group (description, column headings, quick
                // links, CTA…) keyed without its `footer_` prefix, each value
                // resolved for the request locale — one place for the footer
                // to read from, next to the logo/social it already needed.
                'footer' => $rows
                    ->where('group', 'footer')
                    ->mapWithKeys(fn (Setting $setting): array => [
                        Str::after($setting->key, 'footer_') => (new SettingResource($setting))->toArray(request())['value'],
                    ])
                    ->all(),
            ];
        });

        return $this->successResponse($data);
    }
}
