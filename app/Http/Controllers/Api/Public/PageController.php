<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\ContentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\Public\PageResource;
use App\Models\Page;
use App\Services\Pages\ProjectsPageCatalog;
use App\Services\Pages\ServicesPageCatalog;
use App\Support\Api\ApiResponse;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PageController extends Controller
{
    use ApiResponse;

    /**
     * The route segment is Page.key — the route parameter name is kept as
     * `{slug}` for URL stability, but it is resolved as key only, with no
     * separate slug column or fallback.
     *
     * The Services and Projects pages also carry request state. On Services,
     * `?category_key=`, `?page=` and `?per_page=` select the category whose
     * services are listed under the cards and paginate them (see
     * ServicesPageCatalog). Projects uses `?search=`, `?page=` and
     * `?per_page=` for its Project-module listing (see ProjectsPageCatalog).
     * Every other page ignores those parameters and is served as before.
     */
    public function show(Request $request, string $slug): JsonResponse
    {
        $page = Page::query()
            ->where('key', $slug)
            ->where('status', ContentStatus::Published)
            ->first();

        if (! $page) {
            return $this->errorResponse('Page not found.', [], 404);
        }

        $servicesCatalog = null;
        $projectsCatalog = null;

        if ($slug === 'services') {
            $servicesCatalog = ServicesPageCatalog::forRequest($request);

            if ($servicesCatalog === null) {
                return $this->errorResponse('Service category not found.', [], 404);
            }
        }

        if ($slug === 'projects') {
            $projectsCatalog = ProjectsPageCatalog::forRequest($request);
        }

        $registry = app(ContentDefinitionRegistry::class);

        $sectionsQuery = $page->sections()
            ->where('status', ContentStatus::Published)
            ->with(['media', 'items' => fn ($query) => $query->published()->ordered(), 'items.media'])
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($registry->has($slug)) {
            $definedKeys = array_map(
                fn ($s) => $s->sectionKey,
                $registry->forPage($slug)->orderedSections()
            );
            $sectionsQuery->whereIn('section_key', $definedKeys);
        }

        $page->setRelation('sections', $sectionsQuery->get());

        // Set the page relation on each section so PageSectionResource can
        // derive page_key without triggering an extra query per section.
        $page->sections->each->setRelation('page', $page);

        $resource = new PageResource($page);

        if ($servicesCatalog !== null) {
            $resource->withServicesCatalog($servicesCatalog);
        }

        if ($projectsCatalog !== null) {
            $resource->withProjectsCatalog($projectsCatalog);
        }

        return $this->successResponse($resource);
    }
}
