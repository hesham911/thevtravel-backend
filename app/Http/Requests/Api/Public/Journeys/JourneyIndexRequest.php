<?php

namespace App\Http\Requests\Api\Public\Journeys;

use App\Services\Journeys\JourneyCatalogue;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The catalogue's query string. Filters are matched on slugs — stable
 * identifiers that survive a name being edited and mean the same thing in
 * every language — and the sort mode is one of a fixed set, so a crafted
 * `sort` can never reach the query builder.
 */
class JourneyIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'destination' => ['nullable', 'string', 'max:255'],
            'interest' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'string', 'in:'.implode(',', JourneyCatalogue::sortModes())],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.JourneyCatalogue::MAX_PER_PAGE],
            'featured' => ['nullable', 'boolean'],
        ];
    }

    public function destinationSlug(): ?string
    {
        return $this->filled('destination') ? $this->string('destination')->toString() : null;
    }

    public function interestSlug(): ?string
    {
        return $this->filled('interest') ? $this->string('interest')->toString() : null;
    }

    public function sortMode(): string
    {
        $sort = $this->string('sort')->toString();

        return in_array($sort, JourneyCatalogue::sortModes(), true) ? $sort : JourneyCatalogue::SORT_RECOMMENDED;
    }

    public function pageNumber(): int
    {
        return max(1, (int) $this->integer('page', 1));
    }

    public function perPage(): int
    {
        return (int) $this->integer('per_page', JourneyCatalogue::PER_PAGE);
    }

    public function wantsFeaturedOnly(): bool
    {
        return $this->boolean('featured');
    }
}
