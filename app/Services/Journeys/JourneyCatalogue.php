<?php

namespace App\Services\Journeys;

use App\Enums\Journeys\JourneyBookingType;
use App\Models\Destination;
use App\Models\Interest;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Support\Journeys\JourneyPreview;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Every published-journey query the public API makes, in one place.
 *
 * Two rules hold across all of them:
 *
 *  - Only published journeys leave this class. Draft work in progress is
 *    not listed, not counted, not recommended by another journey and not
 *    reachable by slug.
 *  - Ordering is total. Each sort mode ends in `id`, so a page boundary
 *    never drops or repeats a journey because two rows tied on the sort
 *    column.
 */
class JourneyCatalogue
{
    public const SORT_RECOMMENDED = 'recommended';

    public const SORT_PRICE_ASC = 'price-asc';

    public const SORT_PRICE_DESC = 'price-desc';

    public const PER_PAGE = 9;

    public const MAX_PER_PAGE = 48;

    /** @return list<string> */
    public static function sortModes(): array
    {
        return [self::SORT_RECOMMENDED, self::SORT_PRICE_ASC, self::SORT_PRICE_DESC];
    }

    /**
     * The catalogue page: filtered, sorted and paginated server-side.
     *
     * @return LengthAwarePaginator<int, Journey>
     */
    public function paginate(
        ?string $destinationSlug = null,
        ?string $interestSlug = null,
        string $sort = self::SORT_RECOMMENDED,
        int $page = 1,
        int $perPage = self::PER_PAGE,
    ): LengthAwarePaginator {
        $query = $this->publishedCards();

        $this->applyFilters($query, $destinationSlug, $interestSlug);
        $this->applySort($query, $sort);

        return $query->paginate(
            perPage: max(1, min($perPage, self::MAX_PER_PAGE)),
            page: max(1, $page),
        );
    }

    /**
     * The home page's featured row, in the order an admin arranged it.
     *
     * @return Collection<int, Journey>
     */
    public function featured(int $limit = 3): Collection
    {
        return $this->publishedCards()->featured()->limit($limit)->get();
    }

    /**
     * One journey by slug, with everything its detail page renders. Returns
     * null for a slug that does not exist, is still a draft, or has been
     * archived or deleted — the caller answers 404 either way, so a draft
     * URL is indistinguishable from a wrong one.
     */
    public function findPublishedBySlug(string $slug): ?Journey
    {
        return $this->detailQuery()->published()->where('slug', $slug)->first();
    }

    public function findPreviewBySlug(string $slug, string $token): ?Journey
    {
        $journey = $this->detailQuery()->where('slug', $slug)->first();
        if ($journey === null || ! JourneyPreview::allows($token, $journey)) {
            return null;
        }
        $journey->setAttribute('is_preview', true);

        return $journey;
    }

    private function detailQuery(): Builder
    {
        return Journey::query()->with([
            'destination',
            'interest',
            'interest.media',
            'media',
            // Each card list carries its own uploaded icon, so each
            // list's media is loaded with it rather than one query per
            // card while the response renders.
            'features.media',
            'itineraryStops.media',
            'includedItems.media',
            'excludedItems.media',
            'goodToKnowItems.media',
            'galleryImages.media',
            'relatedJourneys' => fn ($query) => $query->published()->withCardRelations(),
        ]);
    }

    /**
     * Destinations that have at least one published journey, each with its
     * count. A destination nobody can book anything in is left out: a
     * filter that can only ever return nothing is worse than no filter.
     *
     * @return Collection<int, Destination>
     */
    public function destinations(bool $featuredOnHomeOnly = false): Collection
    {
        return Destination::query()
            ->published()
            ->withCount(['journeys as published_journeys_count' => fn (Builder $query) => $query->published()])
            ->having('published_journeys_count', '>', 0)
            ->when($featuredOnHomeOnly, fn (Builder $query): Builder => $query->featuredOnHome())
            ->when(! $featuredOnHomeOnly, fn (Builder $query): Builder => $query->ordered())
            ->with('media')
            ->get();
    }

    /**
     * @return Collection<int, Interest>
     */
    public function interests(): Collection
    {
        return Interest::query()
            ->published()
            ->withCount(['journeys as published_journeys_count' => fn (Builder $query) => $query->published()])
            ->having('published_journeys_count', '>', 0)
            ->ordered()
            // The chip's mark is uploaded artwork on the row.
            ->with('media')
            ->get();
    }

    /** @return Builder<Journey> */
    private function publishedCards(): Builder
    {
        return Journey::query()->published()->withCardRelations();
    }

    /** @param  Builder<Journey>  $query */
    private function applyFilters(Builder $query, ?string $destinationSlug, ?string $interestSlug): void
    {
        if (filled($destinationSlug)) {
            $query->whereHas('destination', fn (Builder $q) => $q->where('slug', $destinationSlug));
        }

        if (filled($interestSlug)) {
            $query->whereHas('interest', fn (Builder $q) => $q->where('slug', $interestSlug));
        }
    }

    /**
     * A journey that cannot be priced sorts last in both price orders rather
     * than ahead of every priced one, which is what a NULL would do in
     * ascending order.
     *
     * @param  Builder<Journey>  $query
     */
    public function applySort(Builder $query, string $sort): Builder
    {
        $price = $this->indicativePriceExpression();

        match ($sort) {
            self::SORT_PRICE_ASC => $query
                ->orderByRaw("($price) IS NULL")
                ->orderByRaw("($price) ASC")
                ->orderBy('id'),
            self::SORT_PRICE_DESC => $query
                ->orderByRaw("($price) IS NULL")
                ->orderByRaw("($price) DESC")
                ->orderBy('id'),
            default => $query->ordered(),
        };

        return $query;
    }

    /** The minimum rounded USD fare across configured vehicle tiers. */
    private function indicativePriceExpression(): string
    {
        $rate = JourneyPricingSetting::egpPerUsd();

        if ($rate === null) {
            return 'NULL';
        }

        $prices = [];
        foreach (JourneyBookingType::cases() as $type) {
            foreach ($type->supportedSizes() as $capacity) {
                if ($capacity > 12) {
                    continue;
                }
                $vehicle = $type->vehicleFor($capacity)->costColumn();
                $markup = "CAST(JSON_UNQUOTE(JSON_EXTRACT(passenger_markups, '$.\"$capacity\"')) AS DECIMAL(12,2))";
                $guide = 'CASE WHEN operating_cost_items IS NULL THEN guide_cost_egp ELSE 0 END';
                $permit = 'CASE WHEN operating_cost_items IS NULL THEN permit_cost_per_traveler_egp ELSE 0 END';
                $meal = 'CASE WHEN operating_cost_items IS NULL THEN meal_cost_per_traveler_egp ELSE 0 END';
                $extras = JourneyExtras::indicativeSql($capacity);
                $commercial = JourneyPublication::commercialSql();
                $prices[] = "SELECT CASE WHEN $vehicle >= 0 AND ($guide) >= 0 AND ($permit) >= 0 AND ($meal) >= 0 AND $markup >= 0 AND (currency = 'USD' OR currency IS NULL) AND ($commercial) THEN ROUND((($vehicle + ($guide) + $capacity * (($permit) + ($meal)) + $extras) * (1 + $markup / 100)) / ($rate * $capacity), 2) ELSE NULL END AS price";
            }
        }

        return '(SELECT MIN(price) FROM ('.implode(' UNION ALL ', $prices).') AS bookable_prices)';
    }
}
