<?php

namespace App\Http\Requests\Api\Public\Journeys\Concerns;

use App\Enums\Journeys\JourneyBookingType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

/**
 * The party rules both public journey endpoints share: the quote and the
 * booking ask for the same party in the same words, and a rule that held on
 * one and not the other would mean a customer could be quoted something the
 * booking refuses.
 *
 * What is validated here, and why each one:
 *
 *   booking_type   required, and never substituted. Private and Group are
 *                  different promises about the vehicle; a party of five
 *                  that asked for Private is told so rather than quietly
 *                  moved onto a shared microbus.
 *   party size     against the chosen type's own bounds, which come from
 *                  1–3 Private; larger Group parties are accepted as unpriced
 *                  requests above the twelve-person automatic pricing bands.
 *   infants        counted in full. Every traveller occupies a seat and has
 *                  a permit bought for them, whatever they are charged.
 *   travelers_count  optional, and checked rather than used. The backend
 *                  counts the party itself; a client that sends a total is
 *                  told when it disagrees instead of having it silently
 *                  ignored, because a disagreement means the two sides are
 *                  looking at different parties.
 *
 * No price, discount, vehicle cost, markup or exchange rate has a rule in
 * either request. They are not part of the public contract, so a payload
 * carrying one has the key dropped and the backend's own figure is used.
 */
trait ValidatesJourneyParty
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function partyRules(): array
    {
        $groupMax = JourneyBookingType::Group->maxRequestTravelers();

        return [
            // The extras the customer ticked. Any number, none included:
            // an extra is only charged when it is asked for. The singular
            // key stays accepted for clients that predate multiple extras.
            'selected_options' => ['nullable', 'array', 'max:30'],
            'selected_options.*' => ['string', 'max:64', 'alpha_dash', 'distinct'],
            'selected_option' => ['nullable', 'string', 'max:64', 'alpha_dash'],
            'booking_type' => ['required', 'string', 'in:'.implode(',', array_keys(JourneyBookingType::options()))],

            // At least one adult: an unaccompanied child is not something
            // this service accepts, and there would be nobody to call.
            'adults_count' => ['required', 'integer', 'min:1', 'max:'.$groupMax],

            // Category counts are sufficient; individual ages remain supported for older clients.
            'children_count' => ['sometimes', 'integer', 'min:0', 'max:'.($groupMax - 1)],
            'young_children_count' => ['sometimes', 'integer', 'min:0', 'max:'.($groupMax - 1)],
            'children' => ['nullable', 'array', 'max:'.($groupMax - 1)],
            'children.*' => ['array'],
            'children.*.age' => ['required_without:children.*.date_of_birth', 'nullable', 'integer', 'min:0', 'max:17'],
            'children.*.date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],

            // Checked against the backend's own count, never trusted as it.
            'travelers_count' => ['nullable', 'integer', 'min:1', 'max:'.$groupMax],
        ];
    }

    /**
     * The party rules that need more than one field to decide: whether the
     * size suits the chosen type, and whether a client-supplied total agrees
     * with the party it was sent beside.
     */
    protected function validateParty(Validator $validator): void
    {
        // Only meaningful once the per-field rules have passed; otherwise the
        // customer gets two messages about the same mistake.
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $data = $validator->getData();
        $bookingType = JourneyBookingType::tryFrom((string) ($data['booking_type'] ?? ''));

        if ($bookingType === null) {
            return;
        }

        $adults = (int) ($data['adults_count'] ?? 0);
        $children = is_array($data['children'] ?? null) ? $data['children'] : [];
        $usesCounts = array_key_exists('children_count', $data) || array_key_exists('young_children_count', $data);
        if ($usesCounts && $children !== []) {
            $validator->errors()->add('children', 'Send category counts or individual ages, not both.');

            return;
        }
        $travelers = $adults + ($usesCounts
            ? (int) ($data['children_count'] ?? 0) + (int) ($data['young_children_count'] ?? 0)
            : count($children));

        if (! $bookingType->acceptsRequest($travelers)) {
            $validator->errors()->add('booking_type', __('api.journey_bookings.party_size_out_of_range', [
                'type' => $bookingType->label(),
                'min' => $bookingType->minTravelers(),
                'max' => $bookingType->maxRequestTravelers(),
                'travelers' => $travelers,
            ]));
        }

        $stated = $data['travelers_count'] ?? null;

        if ($stated !== null && (int) $stated !== $travelers) {
            $validator->errors()->add('travelers_count', __('api.journey_bookings.traveler_count_mismatch', [
                'stated' => (int) $stated,
                'counted' => $travelers,
            ]));
        }
    }
}
