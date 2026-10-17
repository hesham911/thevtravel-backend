<?php

namespace App\Http\Controllers\Api\Public\Landing;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\Landing\HeroSlideResource;
use App\Http\Resources\Api\Public\Landing\PageSectionItemResource;
use App\Http\Resources\Api\Public\Landing\PageSectionResource;
use App\Http\Resources\Api\Public\Landing\ProjectResource;
use App\Http\Resources\Api\Public\Landing\ServiceCategoryResource;
use App\Http\Resources\Api\Public\Landing\TestimonialResource;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Project;
use App\Models\ServiceCategory;
use App\Models\Testimonial;
use App\Services\Landing\LandingContentCache;
use App\Services\Localization\ArrayLocalizer;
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

            $categories = ServiceCategory::query()
                ->with(['services' => fn ($query) => $query->where('status', ContentStatus::Published)->orderBy('sort_order')])
                ->where('status', ContentStatus::Published)
                ->orderBy('sort_order')
                ->get();

            $projects = Project::query()
                ->where('status', ContentStatus::Published)
                ->where('is_featured', true)
                ->orderBy('sort_order')
                ->get();

            $testimonials = Testimonial::query()
                ->where('status', ContentStatus::Published)
                ->orderBy('sort_order')
                ->get();

            return [
                'hero' => $this->section($sections, 'hero'),
                'hero_slider' => HeroSlideResource::collection($categories),
                'partners' => $this->section($sections, 'partners'),
                'services' => [
                    ...$this->sectionText($sections, 'our_services'),
                    'categories' => ServiceCategoryResource::collection($categories),
                ],
                'technology_banner' => PageSectionItemResource::collection($sections->get('technology_banner')?->items ?? collect()),
                'our_work' => [
                    ...$this->sectionText($sections, 'our_work'),
                    'projects' => ProjectResource::collection($projects),
                ],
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

    /**
     * Localized scalar fields (title/subtitle/...) for a section, with no
     * `items` key — for sections whose content is merged into another key's
     * response shape (e.g. "our_services" into "services", "our_work" into
     * "our_work" alongside its projects) rather than being exposed as their
     * own top-level section.
     *
     * @param  Collection<string, PageSection>  $sections
     * @return array<string, mixed>
     */
    private function sectionText(Collection $sections, string $key): array
    {
        $section = $sections->get($key);

        return $section ? app(ArrayLocalizer::class)->localize($section->data ?? [], app()->getLocale()) : [];
    }
}
