<?php

namespace App\Http\Resources\Api\Public\Transportation;

use App\Models\TransportationBooking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a guest gets back after asking for a car: their reference, the fact
 * that nothing is booked yet, and the trip as recorded so they can check it.
 *
 * Deliberately narrow. No driver, no price, no administrative note and no
 * internal id — a guest who later quotes their reference is told the rest by
 * a person. `status` is included because the one thing the response has to
 * make unambiguous is that this is a request awaiting review, not a
 * confirmed trip.
 *
 * @mixin TransportationBooking
 */
class TransportationBookingAcknowledgementResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'status' => $this->status->value,
            'trip_type' => $this->trip_type->value,
            'pickup_location' => $this->pickup_location,
            'dropoff_location' => $this->dropoff_location,
            'pickup_at' => $this->pickup_at->toIso8601String(),
            'return_at' => $this->return_at?->toIso8601String(),
            'submitted_at' => $this->created_at->toIso8601String(),
        ];
    }
}
