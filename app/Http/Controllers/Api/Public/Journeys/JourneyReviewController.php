<?php

namespace App\Http\Controllers\Api\Public\Journeys;

use App\Actions\Journeys\SubmitJourneyReview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Public\Journeys\JourneyReviewRequest;
use App\Http\Resources\Api\Public\Journeys\JourneyReviewContextResource;
use App\Models\JourneyBooking;
use App\Support\Api\ApiResponse;
use App\Support\Journeys\ReviewToken;
use Illuminate\Http\JsonResponse;

/**
 * The customer review page's endpoints, reached with a booking's review
 * token.
 *
 * No account and no login: the token in the link is the whole credential,
 * which is why it is long, random and never derived from anything
 * sequential. A token that is malformed, unknown, revoked, cancelled or
 * not yet confirmed gets exactly the same answer — "this link is not
 * available" — so the endpoint cannot be used to find out which bookings
 * exist.
 *
 * A review may be written during the journey or after it. Completion is
 * deliberately not required: waiting for an administrator to mark a booking
 * completed would close the door on the hour a customer is most likely to
 * write.
 *
 * Responses are marked private and uncacheable. The payload belongs to one
 * customer, and a shared cache in front of this API must not keep it.
 */
class JourneyReviewController extends Controller
{
    use ApiResponse;

    /** What the review page shows: the journey, its date, and the photos. */
    public function show(string $token): JsonResponse
    {
        $booking = $this->bookingFor($token);

        if ($booking === null) {
            return $this->unavailable();
        }

        return $this->successResponse(
            new JourneyReviewContextResource($booking),
            __('api.journey_reviews.loaded'),
        )->header('Cache-Control', 'private, no-store');
    }

    public function store(JourneyReviewRequest $request, string $token, SubmitJourneyReview $submitReview): JsonResponse
    {
        $booking = $this->bookingFor($token);

        if ($booking === null) {
            return $this->unavailable();
        }

        ['created' => $created] = $submitReview->handle($booking, $request->validated());

        // A repeated submission is not an error the customer can act on:
        // they wrote their review and it arrived. They are told so, with
        // the booking's context, rather than being shown a failure.
        return $this->successResponse(
            new JourneyReviewContextResource($booking->fresh(['journey', 'review.photos', 'media'])),
            $created ? __('api.journey_reviews.submitted') : __('api.journey_reviews.already_submitted'),
            $created ? 201 : 200,
        )->header('Cache-Control', 'private, no-store');
    }

    /**
     * The booking a token opens, or null for every reason a link might not
     * work. The reasons are deliberately not distinguished in the response.
     */
    private function bookingFor(string $token): ?JourneyBooking
    {
        if (! ReviewToken::matches($token)) {
            return null;
        }

        $booking = JourneyBooking::query()
            ->with(['journey', 'review.photos', 'media'])
            ->where('review_token', $token)
            ->first();

        return $booking?->allowsReviewAccess() === true ? $booking : null;
    }

    private function unavailable(): JsonResponse
    {
        return $this->errorResponse(__('api.journey_reviews.unavailable'), status: 404)
            ->header('Cache-Control', 'private, no-store');
    }
}
