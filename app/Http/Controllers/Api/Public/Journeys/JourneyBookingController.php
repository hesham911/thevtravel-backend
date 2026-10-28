<?php

namespace App\Http\Controllers\Api\Public\Journeys;

use App\Actions\Journeys\CreateJourneyBooking;
use App\Enums\ContentStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Journeys\JourneyBookingRequest;
use App\Http\Requests\Api\Public\Journeys\JourneyPriceQuoteRequest;
use App\Http\Resources\Api\Public\Journeys\JourneyBookingAcknowledgementResource;
use App\Models\Journey;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * The public journey booking endpoints.
 *
 * Two verbs, both of them safe to expose:
 *
 *   quote  what a party would pay on a date. Nothing is created and
 *          nothing is reserved — there is no departure inventory — so this
 *          is simply the backend answering the question the booking form
 *          is about to ask the customer to accept.
 *   store  records the request. A guest may ask for a journey; they cannot
 *          confirm, re-price or cancel one, because each of those is a
 *          conversation with the team that somebody has to record.
 *
 * No customer account is involved. The routes are unauthenticated and the
 * booking belongs to nobody in the system.
 */
class JourneyBookingController extends Controller
{
    use ApiResponse;

    /**
     * The price for a party on a date, calculated by the backend.
     *
     * The frontend may show this figure; it may not send one back. A price
     * that arrives in a booking payload is not read (see
     * JourneyBookingRequest), so the number a customer sees and the number
     * that is stored come from the same place.
     */
    public function quote(JourneyPriceQuoteRequest $request, string $slug, JourneyBookingPricing $pricing): JsonResponse
    {
        $journey = Journey::query()
            ->where('slug', $slug)
            ->where('status', ContentStatus::Published->value)
            ->first();

        if ($journey === null) {
            return $this->errorResponse(__('api.journey_bookings.journey_not_found'), status: 404);
        }

        $quote = $pricing->quote(
            $journey,
            $request->validated('travel_date'),
            (int) $request->validated('adults_count'),
            $request->validated('children') ?? [],
        );

        return $this->successResponse($quote->toPublicArray());
    }

    public function store(JourneyBookingRequest $request, CreateJourneyBooking $createBooking): JsonResponse
    {
        try {
            $booking = $createBooking->handle($request->validated());
        } catch (JourneyBookingException $exception) {
            // A journey that is not published, or a date that has passed
            // between the form being opened and submitted. Reported as a
            // rejected request rather than a server fault.
            return $this->errorResponse($exception->getMessage(), status: 422);
        }

        return $this->successResponse(
            new JourneyBookingAcknowledgementResource($booking),
            __('api.journey_bookings.submitted'),
            201,
        );
    }
}
