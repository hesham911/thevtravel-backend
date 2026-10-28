<?php

namespace App\Http\Controllers\Api\Public\Locations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Locations\LocationReverseRequest;
use App\Http\Requests\Api\Public\Locations\LocationSearchRequest;
use App\Services\Geocoding\GeocodingResult;
use App\Services\Geocoding\GeocodingUnavailableException;
use App\Services\Geocoding\NominatimGeocoder;
use Illuminate\Http\JsonResponse;

/**
 * The geocoding proxy the transfer booking form's location picker talks to.
 *
 * Two endpoints, matching the contract the frontend's own adapter already
 * expects (vtravel-design/services/locationSearchService.js): `search`
 * returns a bare JSON array of {address, latitude, longitude}, and `reverse`
 * returns one such object. Deliberately NOT the application's usual
 * success/data envelope — the adapter was written against this shape before
 * any provider existed, and it is the shape its tests pin down.
 *
 * Why a proxy at all rather than calling a provider from the browser: see
 * App\Services\Geocoding\NominatimGeocoder. In short — the provider's usage
 * policy wants one identifiable caller, the answers are worth caching for
 * every guest rather than one browser, and no credential is ever shipped to
 * a public page.
 *
 * Failure is never silent and never disguised. "No such place" answers an
 * empty array with 200; "the lookup service is down or out of budget"
 * answers 503, so the form can say which it is instead of telling a guest
 * their hotel does not exist.
 */
class LocationController extends Controller
{
    public function __construct(private readonly NominatimGeocoder $geocoder) {}

    public function search(LocationSearchRequest $request): JsonResponse
    {
        try {
            $results = $this->geocoder->search($request->searchTerm(), app()->getLocale());
        } catch (GeocodingUnavailableException $exception) {
            return $this->unavailable($exception);
        }

        return response()->json(array_map(
            fn (GeocodingResult $result): array => $result->toArray(),
            $results,
        ));
    }

    public function reverse(LocationReverseRequest $request): JsonResponse
    {
        try {
            $result = $this->geocoder->reverse($request->latitude(), $request->longitude(), app()->getLocale());
        } catch (GeocodingUnavailableException $exception) {
            return $this->unavailable($exception);
        }

        // 200 with a null address: the point is valid and the provider knows
        // of no address there. The picker shows "address unavailable" for
        // that, which is true, and a 404 would read as a broken endpoint.
        return response()->json($result?->toArray() ?? ['address' => null]);
    }

    private function unavailable(GeocodingUnavailableException $exception): JsonResponse
    {
        return response()->json([
            'message' => __('api.locations.unavailable'),
        ], 503)->header('Retry-After', '60');
    }
}
