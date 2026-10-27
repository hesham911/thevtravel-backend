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
            // At least one adult: an unaccompanied child is not something
            // this service accepts, and the dispatcher has nobody to call.
            'adults_count' => ['required', 'integer', 'min:1', 'max:20'],
            'children_count' => ['nullable', 'integer', 'min:0', 'max:20'],
            'infants_count' => ['nullable', 'integer', 'min:0', 'max:10'],
            'luggage_count' => ['nullable', 'integer', 'min:0', 'max:30'],
        ];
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
