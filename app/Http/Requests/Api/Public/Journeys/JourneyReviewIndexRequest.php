<?php

namespace App\Http\Requests\Api\Public\Journeys;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A page of a journey's published reviews.
 *
 * The page size is bounded here rather than taken as given: a public
 * endpoint that accepts per_page=10000 is a way to make the database do a
 * lot of work for free.
 */
class JourneyReviewIndexRequest extends FormRequest
{
    public const PER_PAGE = 10;

    public const MAX_PER_PAGE = 50;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::PER_PAGE);
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }
}
