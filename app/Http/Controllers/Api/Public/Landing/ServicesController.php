<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\Landing\ServiceCategoryResource;
use App\Models\ServiceCategory;
use App\Services\Landing\LandingContentCache;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class ServicesController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly LandingContentCache $cache) {}

    public function __invoke(): JsonResponse
    {
        $data = $this->cache->remember('services', function () {
            $categories = ServiceCategory::query()
                ->with(['services' => fn ($query) => $query->where('status', ContentStatus::Published)->orderBy('sort_order')])
                ->where('status', ContentStatus::Published)
                ->orderBy('sort_order')
                ->get();

            return ServiceCategoryResource::collection($categories);
        });

        return $this->successResponse($data);
    }
}
