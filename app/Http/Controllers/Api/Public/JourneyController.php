<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Journeys\JourneyIndexRequest;
use App\Http\Resources\Api\Public\Journeys\JourneyCardResource;
use App\Http\Resources\Api\Public\Journeys\JourneyDetailResource;
use App\Http\Resources\Api\Public\Journeys\JourneyFilterResource;
use App\Services\Journeys\JourneyCatalogue;
use App\Support\Api\ApiResponse;
use App\Support\Pricing\AgeBandPricing;
use Illuminate\Http\JsonResponse;

/**
 * The public journey catalogue: the list behind /journeys, one journey by
 * slug, and the filter vocabulary both the catalogue controls and the home
 * page's destination cards are built from.
 *
 * Filtering, sorting and pagination all happen in the database — the
 * frontend asks for a page and gets that page, rather than the whole
 * catalogue to slice locally.
 *
 * Nothing unpublished leaves here, through any of the three endpoints.
 */
class JourneyController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly JourneyCatalogue $catalogue) {}

    public function index(JourneyIndexRequest $request): JsonResponse
    {
        // The home page asks for its featured row through the same endpoint:
        // it is a short, admin-ordered list rather than a page of results, so
        // it answers without the pagination envelope.
        if ($request->wantsFeaturedOnly()) {
            return $this->successResponse([
                'journeys' => JourneyCardResource::collection(
                    $this->catalogue->featured($request->perPage())
                ),
            ]);
        }

        $journeys = $this->catalogue->paginate(
            destinationSlug: $request->destinationSlug(),
            interestSlug: $request->interestSlug(),
            sort: $request->sortMode(),
            page: $request->pageNumber(),
            perPage: $request->perPage(),
        );

        return $this->paginatedResponse(
            JourneyCardResource::collection($journeys),
            extra: [
                'applied' => [
                    'destination' => $request->destinationSlug(),
                    'interest' => $request->interestSlug(),
                    'sort' => $request->sortMode(),
                ],
            ],
        );
    }

    /**
     * The catalogue's filter vocabulary, plus the age-band policy, in one
     * request — a page builds its destination select, its interest chips
     * and its home-page destination cards without a round trip each.
     */
    public function filters(): JsonResponse
    {
        $locale = app()->getLocale();
        $destinations = $this->catalogue->destinations();

        return $this->successResponse([
            'destinations' => JourneyFilterResource::destinations($destinations, $locale),
            'interests' => JourneyFilterResource::interests($this->catalogue->interests(), $locale),
            'home_destinations' => JourneyFilterResource::destinationCards(
                $this->catalogue->destinations(featuredOnHomeOnly: true),
                $locale,
            ),
            'sorts' => JourneyCatalogue::sortModes(),
            // The same policy every journey is priced by, unpriced, so a
            // consumer can label the bands without asking for a journey.
            'age_bands' => AgeBandPricing::pricedBands(null),
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $journey = $this->catalogue->findPublishedBySlug($slug);

        // A draft's URL answers exactly as an unknown slug does, so the
        // 404 never reveals that the journey exists.
        if ($journey === null) {
            return $this->errorResponse('Journey not found.', [], 404);
        }

        return $this->successResponse(new JourneyDetailResource($journey));
    }
}
