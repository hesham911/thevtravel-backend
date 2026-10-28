<?php

namespace App\Http\Requests\Api\Public\Locations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A place search from the transfer booking form.
 *
 * Three characters is the same floor the form itself enforces, stated here
 * so a shorter query is refused before it reaches a provider whose usage
 * policy this application has to respect — a one-letter search is thousands
 * of results nobody wanted.
 */
class LocationSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:3', 'max:200'],
        ];
    }

    /** Named `searchTerm`, not `query`: Request::query() is the query string. */
    public function searchTerm(): string
    {
        return trim((string) $this->validated()['q']);
    }
}
