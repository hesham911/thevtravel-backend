<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\Landing\PageSectionResource;
use App\Http\Resources\Api\Public\Landing\TeamMemberResource;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\TeamMember;
use App\Services\Landing\LandingContentCache;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class AboutUsController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly LandingContentCache $cache) {}

    public function __invoke(): JsonResponse
    {
        $data = $this->cache->remember('about-us', function (): array {
            $sections = $this->publishedSections();

            $team = TeamMember::query()
                ->published()
                ->ordered()
                ->with('media')
                ->get();

            return [
                'hero' => $this->section($sections, 'hero'),
                'who_we_are' => $this->section($sections, 'who_we_are'),
                'why_choose_us' => $this->section($sections, 'why_choose_us'),
                'stats' => $this->section($sections, 'stats'),
                'team' => TeamMemberResource::collection($team),
            ];
        });

        return $this->successResponse($data);
    }

    /** @return Collection<string, PageSection> */
    private function publishedSections(): Collection
    {
        $page = Page::query()
            ->where('key', 'about-us')
            ->with(['sections' => function ($query) {
                $query->where('status', ContentStatus::Published)
                    ->orderBy('sort_order')
                    ->with(['items' => fn ($itemsQuery) => $itemsQuery->where('status', ContentStatus::Published)->orderBy('sort_order')]);
            }])
            ->first();

        return $page?->sections->keyBy('section_key') ?? collect();
    }

    /** @param  Collection<string, PageSection>  $sections */
    private function section(Collection $sections, string $key): ?PageSectionResource
    {
        return $sections->has($key) ? new PageSectionResource($sections->get($key)) : null;
    }
}
