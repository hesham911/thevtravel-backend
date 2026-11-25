<?php

namespace App\Http\Controllers\Api\Public\Journeys;

use App\Actions\Journeys\CreateJourneyBooking;
use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\StaleJourneyQuoteException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Journeys\JourneyBookingRequest;
use App\Http\Requests\Api\Public\Journeys\JourneyPriceQuoteRequest;
use App\Http\Resources\Api\Public\Journeys\JourneyBookingAcknowledgementResource;
use App\Models\Journey;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Api\ApiResponse;
use App\Support\Journeys\QuoteSignature;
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

        $children = $request->validated('children') ?? [];
        $bookingType = JourneyBookingType::from((string) $request->validated('booking_type'));

        try {
            $quote = $pricing->quote(
                $journey,
                $request->validated('travel_date'),
                (int) $request->validated('adults_count'),
                $children,
                $bookingType,
                $request->validated('selected_options') ?? $request->validated('selected_option'),
                $request->has('children_count') ? (int) $request->validated('children_count') : null,
                $request->has('young_children_count') ? (int) $request->validated('young_children_count') : null,
            );
        } catch (JourneyBookingException $exception) {
            // The journey has no operating costs configured for this party
            // size, or no exchange rate is set. Reported as a refusal with
            // the reason rather than as a price: a journey that cannot be
            // costed is not quoted from its old catalogue number and is not
            // quoted at zero.
            return $this->errorResponse($exception->getMessage(), status: 422);
        }

        return $this->successResponse([
            ...$quote->toPublicArray(),
            // Evidence of which quote was shown, to be sent back with the
            // booking. It cannot set a price — the backend recalculates —
            // and can only stop the customer being booked at a figure that
            // moved while their form was open.
            'quote_token' => $quote->isPriceOnRequest() ? null : QuoteSignature::issue($journey, $quote, $children),
            'quote_expires_in_minutes' => (int) config('journeys.quote_ttl_minutes'),
        ]);
    }

    public function store(JourneyBookingRequest $request, CreateJourneyBooking $createBooking): JsonResponse
    {
        try {
            $booking = $createBooking->handle($request->validated());
        } catch (StaleJourneyQuoteException) {
            // 409 Conflict, not 422: nothing the customer typed is wrong.
            // The price moved while their form was open, and the remedy is
            // to fetch the current quote and ask them to accept it — a
            // different answer from "this request is invalid", which is why
            // it gets a different status.
            //
            // The customer's own wording, not the exception's. The domain
            // message is written for an administrator reading a dashboard
            // ("the customer must review…"); a guest is the customer and
            // should be addressed as one.
            return $this->errorResponse(__('api.journey_bookings.quote_stale'), status: 409);
        } catch (JourneyBookingException $exception) {
            // A journey that is not published, a date that has passed
            // between the form being opened and submitted, a journey with no
            // configured costs — or a price that moved while the form was
            // open. Reported as a rejected request rather than a server
            // fault; the frontend fetches a fresh quote and asks the
            // customer to accept it.
            return $this->errorResponse($exception->getMessage(), status: 422);
        }

        return $this->successResponse(
            new JourneyBookingAcknowledgementResource($booking),
            __('api.journey_bookings.submitted'),
            201,
        );
    }
}
