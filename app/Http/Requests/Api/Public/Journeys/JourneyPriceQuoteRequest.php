<?php

namespace App\Http\Requests\Api\Public\Journeys;

use App\Http\Requests\Api\Public\Journeys\Concerns\ValidatesJourneyParty;
use App\Support\Journeys\JourneyBusinessDate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * What a party would pay for a journey on a date.
 *
 * The booking form asks for this so the customer sees a real figure before
 * they commit — and so the figure they see is the one the backend would
 * store. Nothing is created and nothing is remembered; the quote is not an
 * offer and carries no reservation, because there is no inventory to
 * reserve.
 *
 * It does return a signed token proving which quote was shown, which the
 * booking request may send back so the customer cannot be booked at a price
 * that moved while their form was open. That token is evidence, never an
 * authority: see QuoteSignature.
 */
class JourneyPriceQuoteRequest extends FormRequest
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
            'travel_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.JourneyBusinessDate::today()->toDateString()],
            ...$this->partyRules(),
        ];
    }

    public function after(): array
    {
        return [fn (Validator $validator) => $this->validateParty($validator)];
    }
}
