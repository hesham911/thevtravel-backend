<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\Landing\PageSectionItemResource;
use App\Http\Resources\Api\Public\Landing\PageSectionResource;
use App\Http\Resources\Api\Public\Landing\TestimonialResource;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Testimonial;
use App\Services\Landing\LandingContentCache;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class HomeController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly LandingContentCache $cache) {}

    public function __invoke(): JsonResponse
    {
        $data = $this->cache->remember('home', function (): array {
            $sections = $this->publishedSections();

            $testimonials = Testimonial::query()
                ->where('status', ContentStatus::Published)
                ->orderBy('sort_order')
                ->get();

            return [
                'hero' => $this->section($sections, 'hero'),
                'partners' => $this->section($sections, 'partners'),
                'technology_banner' => PageSectionItemResource::collection($sections->get('technology_banner')?->items ?? collect()),
                'working_process' => $this->section($sections, 'working_process'),
                'technology_highlights' => $this->section($sections, 'technology_highlights'),
                'payment_options' => $this->section($sections, 'payment_options'),
                'insights' => $this->section($sections, 'insights'),
                'testimonials' => TestimonialResource::collection($testimonials),
                'cta_banner' => $this->section($sections, 'cta_banner'),
            ];
        });

        return $this->successResponse($data);
    }

    /** @return Collection<string, PageSection> */
    private function publishedSections(): Collection
    {
        $page = Page::query()
            ->where('key', 'home')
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
