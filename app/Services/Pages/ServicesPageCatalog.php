<?php

namespace App\Services\Pages;

use App\Http\Resources\Api\Public\Landing\ServiceResource;
use App\Http\Resources\Api\Public\ServicesPageCategoryResource;
use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The Services page's business data for one request of
 * GET /api/public/pages/services — resolved by PageController only for
 * that page and handed to PageResource, so the generic page endpoint stays
 * generic and no other page ever queries the Service module:
 *
 *  - `categories`: the published Service Categories in dashboard order with
 *    their published Services (names) and card image eager-loaded. They are
 *    exposed at page level and shared with PageSectionResource so the
 *    editorial categories section never queries them again.
 *  - `selectedCategory`: the category the page shows as active.
 *    `?category_key=`
 *    picks it by the category's stable key (never its translated name) and
 *    is resolved against the cards themselves, so a draft, archived or
 *    soft-deleted category is "not found" exactly like an unknown key —
 *    forRequest() then returns null and the controller answers 404 rather
 *    than silently listing another category. Omitted, the first card is
 *    selected (the same key the section reports as default_category_key).
 *  - `services`: the selected category's published Services in sort order,
 *    paginated (?page=, ?per_page= — default DEFAULT_PER_PAGE, clamped to
 *    1..MAX_PER_PAGE) with their `image` media eager-loaded. The paginator
 *    is built on the current request, so its links point back at
 *    /api/public/pages/services and keep category_key/per_page.
 *
 * ServiceCategory and Service stay the single source of truth: nothing
 * here is copied into page_sections or page_section_items.
 */
final class ServicesPageCatalog
{
    public const DEFAULT_PER_PAGE = 6;

    public const MAX_PER_PAGE = 50;

    /**
     * @param  Collection<int, ServiceCategory>  $categories
     * @param  LengthAwarePaginatorContract<int, Service>  $services
     */
    private function __construct(
        public readonly Collection $categories,
        public readonly ?ServiceCategory $selectedCategory,
        public readonly LengthAwarePaginatorContract $services,
    ) {}

    /** Null when `category_key` was supplied but matches no published category. */
    public static function forRequest(Request $request): ?self
    {
        $categories = ServiceCategory::query()
            ->published()
            ->ordered()
            ->with(['media', 'services' => fn ($query) => $query->published()->ordered()])
            ->get();

        $selected = $request->filled('category_key')
            ? $categories->firstWhere('key', $request->string('category_key')->toString())
            : $categories->first();

        if ($selected === null && $request->filled('category_key')) {
            return null;
        }

        return new self($categories, $selected, self::paginateServices($request, $selected));
    }

    /** @return LengthAwarePaginatorContract<int, Service> */
    private static function paginateServices(Request $request, ?ServiceCategory $category): LengthAwarePaginatorContract
    {
        $perPage = self::perPage($request);

        if ($category === null) {
            // No published category at all: an empty first page, not an error.
            return new LengthAwarePaginator([], 0, $perPage, 1, ['path' => $request->url()]);
        }

        return Service::query()
            ->published()
            ->where('service_category_id', $category->id)
            ->ordered()
            ->with('media')
            ->paginate($perPage)
            ->appends($request->query());
    }

    /** `per_page` clamped to 1..MAX_PER_PAGE; anything non-numeric means the default. */
    private static function perPage(Request $request): int
    {
        $requested = $request->query('per_page');

        $perPage = is_numeric($requested) ? (int) $requested : self::DEFAULT_PER_PAGE;

        return max(1, min($perPage, self::MAX_PER_PAGE));
    }

    /** @return array<int, array<string, mixed>> */
    public function categoriesPayload(Request $request): array
    {
        $selectedCategoryKey = $this->selectedCategory?->key;

        return $this->categories
            ->map(fn (ServiceCategory $category): array => (new ServicesPageCategoryResource(
                $category,
                $selectedCategoryKey,
            ))->resolve($request))
            ->all();
    }

    /**
     * The paginated list in the project's standard data/meta/links shape
     * (the same one ApiResponse::paginatedResponse() produces), nested
     * under the page because it is page-level dynamic data.
     *
     * @return array{data: mixed, meta: array<string, int>, links: array<string, ?string>}
     */
    public function servicesPayload(): array
    {
        $paginator = $this->services;

        return [
            'data' => ServiceResource::collection($paginator),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'links' => [
                'first' => $paginator->url(1),
                'last' => $paginator->url($paginator->lastPage()),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ],
        ];
    }
}
