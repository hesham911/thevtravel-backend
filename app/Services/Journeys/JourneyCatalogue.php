<?php

namespace App\Services\Journeys;

use App\Models\Destination;
use App\Models\Interest;
use App\Models\Journey;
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
        return Journey::query()
            ->published()
            ->where('slug', $slug)
            ->with([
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
                'goodToKnowItems.media',
                'galleryImages.media',
                'relatedJourneys' => fn ($query) => $query->published()->withCardRelations(),
            ])
            ->first();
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
    private function applySort(Builder $query, string $sort): void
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
    }

    /**
     * SQL for the cheapest adult price a journey can be booked at, so price
     * sorting orders by a figure a customer could actually pay.
     *
     * It no longer sorts on `base_adult_price`. That column holds a number
     * somebody typed before the operation knew what a day costs, and
     * ordering a catalogue by it would put the cards in an order that has
     * nothing to do with the prices printed on them.
     *
     * The expression mirrors JourneyCostPricing for the largest party each
     * journey is configured for, where the per-head price is lowest — the
     * vehicle and the guide are divided by more people. Two deliberate
     * simplifications, neither of which can reorder two journeys that a
     * customer would see as differently priced:
     *
     *  - the exchange rate is left out. It is one global number, so it
     *    scales every journey identically and cannot change their order.
     *  - the round-up to whole dollars is left out. It moves a price by
     *    under a dollar, and the tie-break on `id` keeps the ordering total
     *    regardless.
     *
     * A journey missing any cost its cheapest size needs yields NULL, which
     * sorts last — the same journey the card shows as "price on request".
     */
    private function indicativePriceExpression(): string
    {
        $privateMax = (int) config('journeys.party.private_max');
        $microbusMax = (int) config('journeys.vehicles.microbus.max_capacity');
        $minibusMax = (int) config('journeys.vehicles.minibus.max_capacity');

        $perHead = 'permit_cost_per_traveler_egp + meal_cost_per_traveler_egp';
        $groupMarkup = '(1 + group_markup_percentage / 100)';
        $privateMarkup = '(1 + private_markup_percentage / 100)';

        return <<<SQL
            CASE
                WHEN minibus_cost_egp IS NOT NULL
                    AND guide_cost_egp IS NOT NULL
                    AND permit_cost_per_traveler_egp IS NOT NULL
                    AND meal_cost_per_traveler_egp IS NOT NULL
                    AND group_markup_percentage IS NOT NULL
                THEN (((minibus_cost_egp + guide_cost_egp) / {$minibusMax}) + {$perHead}) * {$groupMarkup}
                WHEN microbus_cost_egp IS NOT NULL
                    AND guide_cost_egp IS NOT NULL
                    AND permit_cost_per_traveler_egp IS NOT NULL
                    AND meal_cost_per_traveler_egp IS NOT NULL
                    AND group_markup_percentage IS NOT NULL
                THEN (((microbus_cost_egp + guide_cost_egp) / {$microbusMax}) + {$perHead}) * {$groupMarkup}
                WHEN private_vehicle_cost_egp IS NOT NULL
                    AND guide_cost_egp IS NOT NULL
                    AND permit_cost_per_traveler_egp IS NOT NULL
                    AND meal_cost_per_traveler_egp IS NOT NULL
                    AND private_markup_percentage IS NOT NULL
                THEN (((private_vehicle_cost_egp + guide_cost_egp) / {$privateMax}) + {$perHead}) * {$privateMarkup}
                ELSE NULL
            END
            SQL;
    }
}
