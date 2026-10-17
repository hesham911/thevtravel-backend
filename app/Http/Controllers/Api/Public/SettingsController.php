<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\SettingResource;
use App\Models\ServiceCategory;
use App\Models\Setting;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class SettingsController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        $settings = Setting::where('is_public', true)->get();

        $grouped = $settings->groupBy('group')->map(
            fn ($group) => SettingResource::collection($group)->resolve()
        );

        // Not an actual Setting row: mirrors the published service categories
        // so the footer's "Solution" column never drifts from the Services
        // page, the same way SiteSettingsController exposes it under /settings.
        $grouped->put('footer', [
            ...$grouped->get('footer', []),
            ['key' => 'footer_solutions_links', 'value' => ServiceCategory::footerLinks(), 'group' => 'footer'],
        ]);

        return $this->successResponse($grouped);
    }
}
