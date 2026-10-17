<?php

namespace App\Services\Pages;

use App\Http\Resources\Api\Public\Landing\ProjectResource;
use App\Models\Project;
use App\Support\Localization\PublicLocales;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as LengthAwarePaginatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The Project module data appended to GET /api/public/pages/projects.
 * Project remains the single source of truth; the CMS owns only the hero.
 */
final class ProjectsPageCatalog
{
    public const DEFAULT_PER_PAGE = 6;

    public const MAX_PER_PAGE = 50;

    /** @param  LengthAwarePaginatorContract<int, Project>  $projects */
    private function __construct(public readonly LengthAwarePaginatorContract $projects) {}

    public static function forRequest(Request $request): self
    {
        $query = Project::query()
            ->published()
            ->ordered()
            ->with('media');

        if ($request->filled('search')) {
            self::applySearch($query, $request->string('search')->toString());
        }

        $projects = $query
            ->paginate(self::perPage($request))
            ->appends($request->query());

        return new self($projects);
    }

    /** @return array{data: mixed, meta: array<string, int>, links: array<string, ?string>} */
    public function projectsPayload(): array
    {
        $paginator = $this->projects;

        return [
            'data' => ProjectResource::collection($paginator),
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

    private static function applySearch(Builder $query, string $search): void
    {
        $query->where(function (Builder $searchQuery) use ($search): void {
            $searchQuery->where('client_name', 'like', "%{$search}%");

            foreach (PublicLocales::all() as $locale) {
                $searchQuery
                    ->orWhere("title->{$locale}", 'like', "%{$search}%")
                    ->orWhere("description->{$locale}", 'like', "%{$search}%");
            }
        });
    }

    private static function perPage(Request $request): int
    {
        $requested = $request->query('per_page');
        $perPage = is_numeric($requested) ? (int) $requested : self::DEFAULT_PER_PAGE;

        return max(1, min($perPage, self::MAX_PER_PAGE));
    }
}
