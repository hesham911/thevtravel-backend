<?php

namespace App\Http\Requests\Api\Public\Transportation;

use App\Enums\Transportation\TripType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A guest's transportation request.
 *
 * The rules here are the whole public contract. Only the fields below are
 * ever read — price, status, driver, administrative notes and the booking
 * reference are not among them and have no rule, so a payload carrying them
 * is accepted and they are silently dropped rather than rejected: a guest
 * sending an extra key should not be told which administrative fields exist.
 * The creating action reads the validated array key by key, which is the
 * second half of that guarantee.
 *
 * The return leg and the waiting fields are gated on the trip type and the
 * waiting flag with `prohibited_unless`, not merely left optional. A return
 * time on a one-way trip, or a waiting duration nobody asked to wait for, is
 * a mistake in the caller — accepting it would leave a booking whose stored
 * detail contradicts its own type.
 */
class TransportationBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            // ── Customer ──────────────────────────────────────────────────
            'full_name' => ['required', 'string', 'max:255'],
            // The calling code and the national number are collected
            // separately because that is how the booking form asks for them.
            // Digits only, with an optional leading "+" on the code.
            'phone_country_code' => ['required', 'string', 'regex:/^\+?[0-9]{1,4}$/'],
            'phone_number' => ['required', 'string', 'regex:/^[0-9][0-9\s\-]{5,19}$/'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],

            // ── Trip ─────────────────────────────────────────────────────
            'pickup_location' => ['required', 'string', 'max:500'],
            'dropoff_location' => ['required', 'string', 'max:500'],
            // The point the guest chose on the map, where they chose one.
            // Optional and independent of the address: a typed address with
            // no pin is an ordinary booking, and the form clears a stale pin
            // itself when the address is edited by hand. Bounded by the
            // globe, not by Egypt — the dispatcher, not a validator, decides
            // what is out of area.
            'pickup_latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:pickup_longitude'],
            'pickup_longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:pickup_latitude'],
            'dropoff_latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:dropoff_longitude'],
            'dropoff_longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:dropoff_latitude'],
            'address_details' => ['nullable', 'string', 'max:1000'],
            'pickup_at' => ['required', 'date', 'after:now'],
            'trip_type' => ['required', Rule::enum(TripType::class)],

            'return_at' => [
                'required_if:trip_type,'.TripType::Return->value,
                'prohibited_unless:trip_type,'.TripType::Return->value,
                'nullable',
                'date',
                'after:pickup_at',
            ],
            'return_dropoff_location' => [
                'prohibited_unless:trip_type,'.TripType::Return->value,
                'nullable',
                'string',
                'max:500',
            ],

            // Waiting is its own request, independent of the trip type: a
            // one-way guest can ask the driver to wait while they collect
            // keys just as a return guest can.
            'driver_waiting_requested' => ['nullable', 'boolean'],
            'estimated_waiting_minutes' => [
                'prohibited_unless:driver_waiting_requested,1,true',
                'nullable',
                'integer',
                'min:5',
                'max:1440',
            ],

            // ── Party ────────────────────────────────────────────────────
            // The three traveller categories are the contiguous, non-
            // overlapping age bands TravelerCategory states: adults are over
            // 12, children are 5 to 12 inclusive, young children are under
            // 5. A traveller belongs to exactly one of them, so a guest who
            // counts correctly cannot count anyone twice.
            //
            // At least one adult: an unaccompanied child is not something
            // this service accepts, and the dispatcher has nobody to call.
            'adults_count' => ['required', 'integer', 'min:1', 'max:20'],
            'children_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'young_children_count' => ['nullable', 'integer', 'min:0', 'max:10'],
            'luggage_count' => ['nullable', 'integer', 'min:0', 'max:30'],
        ];
    }

    /**
     * The under-fives count used to be submitted as `infants_count`, which
     * named a baby rather than the under-five age band the field has always
     * meant. The old key is still accepted and folded into the new one so a
     * client built against the previous contract keeps working, and the two
     * can never be submitted as separate groups of children: whichever
     * arrives, exactly one count is validated and stored.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->has('young_children_count') && $this->has('infants_count')) {
            $this->merge(['young_children_count' => $this->input('infants_count')]);
        }
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'return_at.prohibited_unless' => __('api.transportation.return_not_allowed'),
            'return_dropoff_location.prohibited_unless' => __('api.transportation.return_not_allowed'),
            'estimated_waiting_minutes.prohibited_unless' => __('api.transportation.waiting_not_requested'),
        ];
    }
}
