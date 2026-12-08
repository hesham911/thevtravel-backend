<?php

namespace App\Http\Requests\Api\Public\Journeys;

use App\Http\Requests\Api\Public\Journeys\Concerns\ValidatesJourneyParty;
use App\Support\Journeys\JourneyBusinessDate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A guest's request for a journey.
 *
 * The rules here are the whole public contract. Only these fields are ever
 * read: no price, no status, no driver, no guide, no administrative note has
 * a rule, so a payload carrying one is accepted and the key is silently
 * dropped rather than rejected — a guest sending an extra key should not be
 * told which administrative fields exist. The creating action reads the
 * validated array key by key, which is the second half of that guarantee.
 *
 * A price sent by the browser is deliberately not in this contract. The
 * backend calculates what the journey costs; a figure from a page that
 * anybody can edit is never stored and never compared.
 *
 * Children are sent individually because each one is priced on their own
 * age. `age` is the child's age ON THE TRAVEL DATE — an age by itself
 * carries no birthday, so it cannot be aged forward without inventing one,
 * and the field is named and documented accordingly. A client that knows
 * the birth date may send `date_of_birth` instead, and the age is then
 * computed for the travel date exactly.
 *
 * No passenger names, passports or documents are collected. There is
 * nowhere here to send them.
 */
class JourneyBookingRequest extends FormRequest
{
    use ValidatesJourneyParty;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'journey_id' => ['required', 'integer', 'exists:journeys,id'],

            // ── Customer ─────────────────────────────────────────────────
            'full_name' => ['required', 'string', 'max:255'],
            'phone_country_code' => ['required', 'string', 'regex:/^\+?[0-9]{1,4}$/'],
            'phone_number' => ['required', 'string', 'regex:/^[0-9][0-9\s\-]{5,19}$/'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],

            // ── Travel ───────────────────────────────────────────────────
            // Any future date is acceptable: there is no departure inventory
            // and no capacity to check. Availability is confirmed by a
            // person, on WhatsApp.
            'travel_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.JourneyBusinessDate::today()->toDateString()],

            // ── Party ────────────────────────────────────────────────────
            // Shared with the quote endpoint, so a party that was quoted can
            // always be booked and vice versa.
            ...$this->partyRules(),

            // ── The quote the customer was looking at ───────────────────
            // Evidence that the price on their screen is the price the
            // backend would calculate now. The backend recalculates
            // regardless and books at ITS figure; this token can only cause
            // a refusal, never set a price. Nullable in the contract because
            // an administrator entering a phone booking has no token; the
            // public controller requires one.
            'quote_token' => ['nullable', 'string', 'max:4096'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateParty($validator)];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'children.*.age' => __('admin.journey_bookings.children_ages'),
            'children.*.date_of_birth' => __('admin.journey_bookings.children_ages'),
        ];
    }
}
