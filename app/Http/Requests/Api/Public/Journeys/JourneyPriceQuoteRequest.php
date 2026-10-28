<?php

namespace App\Http\Requests\Api\Public\Journeys;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What a party would pay for a journey on a date.
 *
 * The booking form asks for this so the customer sees a real figure before
 * they commit — and so the figure they see is the one the backend would
 * store. Nothing is created and nothing is remembered; the quote is not an
 * offer and carries no reservation, because there is no inventory to
 * reserve.
 */
class JourneyPriceQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'travel_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'adults_count' => ['required', 'integer', 'min:1', 'max:30'],
            'children' => ['nullable', 'array', 'max:20'],
            'children.*' => ['array'],
            'children.*.age' => ['required_without:children.*.date_of_birth', 'nullable', 'integer', 'min:0', 'max:17'],
            'children.*.date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
        ];
    }
}
