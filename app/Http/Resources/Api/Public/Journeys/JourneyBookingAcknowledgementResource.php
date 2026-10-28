<?php

namespace App\Http\Resources\Api\Public\Journeys;

use App\Models\JourneyBooking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a guest is told after asking for a journey.
 *
 * The reference, so they can quote it on WhatsApp, the journey and date so
 * they can see what was received, and the price the BACKEND calculated —
 * which is the figure the conversation will start from, whatever the page
 * showed.
 *
 * Not here: the review token, anything administrative, and any suggestion
 * that the booking is confirmed. It is a request until a person confirms
 * it, and the message says so.
 *
 * @mixin JourneyBooking
 */
class JourneyBookingAcknowledgementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'status' => $this->status->value,
            'journey' => [
                'slug' => $this->resource->journey?->slug,
                'title' => $this->resource->journey?->getTranslation('title', app()->getLocale()),
            ],
            'travel_date' => $this->travel_date->toDateString(),
            'adults_count' => $this->adults_count,
            'children_count' => $this->children_count,
            'price' => [
                // Null when the journey carries no price: the request is
                // still taken, and the team agrees a figure by hand.
                'calculated_total' => $this->original_price_amount,
                'currency' => $this->currency,
                'price_on_request' => $this->original_price_amount === null,
            ],
        ];
    }
}
