<?php

namespace App\Http\Controllers\Api\Public\Transportation;

use App\Actions\Transportation\CreateGuestTransportationBooking;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Transportation\TransportationBookingRequest;
use App\Http\Resources\Api\Public\Transportation\TransportationBookingAcknowledgementResource;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * The public transportation request endpoint.
 *
 * One verb only. A guest may ask for a car; they cannot change, confirm or
 * cancel a request afterwards, because every one of those is a conversation
 * with the dispatcher that then has to be recorded by the person who had it.
 * Nothing in the project asks for guest self-service here, so no endpoint
 * exists for it.
 *
 * No customer account is involved: the route is unauthenticated and the
 * booking belongs to nobody in the system.
 */
class TransportationBookingController extends Controller
{
    use ApiResponse;

    public function store(
        TransportationBookingRequest $request,
        CreateGuestTransportationBooking $createBooking,
    ): JsonResponse {
        $booking = $createBooking->handle($request->validated());

        return $this->successResponse(
            new TransportationBookingAcknowledgementResource($booking),
            __('api.transportation.submitted'),
            201,
        );
    }
}
