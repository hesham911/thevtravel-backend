<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\Landing\PageSectionResource;
use App\Models\Page;
use App\Services\Landing\LandingContentCache;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

class TermsController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly LandingContentCache $cache) {}

    public function __invoke(): JsonResponse
    {
        $approved = Page::query()->where('key', 'terms-and-conditions')->published()->first();
        if ($approved === null || ! $approved->hasApprovedLegalContent()) {
            return $this->errorResponse('Terms and conditions are not available.', [], 404);
        }

        $data = $this->cache->remember('terms-and-conditions', function (): ?PageSectionResource {
            $page = Page::query()
                ->where('key', 'terms-and-conditions')
                ->published()
                ->with(['sections' => fn ($query) => $query->where('status', ContentStatus::Published)->orderBy('sort_order')])
                ->first();

            $content = $page?->hasApprovedLegalContent() ? $page->sections->first() : null;

            return $content !== null ? new PageSectionResource($content) : null;
        });

        if ($data === null) {
            return $this->errorResponse('Terms and conditions are not available.', [], 404);
        }

        return $this->successResponse($data);
    }
}
