<?php

namespace App\Services\Journeys;

use App\Models\Journey;

/**
 * The rating figures shown above a journey's reviews.
 *
 * Built only from published reviews, because those are the only ones a
 * visitor can see: an average that included pending or rejected reviews
 * would not match the list underneath it, and a reader who adds the stars
 * up would be right and the page wrong.
 *
 * A journey with no published reviews gets a null average and a zero count,
 * never 0.0 stars — the frontend already has an honest empty state for
 * exactly this, and a zero would read as "rated nought out of five".
 */
final class JourneyReviewSummary
{
    /**
     * @return array{average_rating: string|null, count: int, distribution: list<int>}
     */
    public static function for(Journey $journey): array
    {
        // Aggregates loaded with the listing query are reused rather than
        // re-queried, so a page of cards does not run a query per card.
        $count = $journey->published_reviews_count !== null
            ? (int) $journey->published_reviews_count
            : $journey->publishedReviews()->count();

        if ($count === 0) {
            return ['average_rating' => null, 'count' => 0, 'distribution' => [0, 0, 0, 0, 0]];
        }

        $average = $journey->published_reviews_avg_rating !== null
            ? (float) $journey->published_reviews_avg_rating
            : (float) $journey->publishedReviews()->avg('rating');

        return [
            'average_rating' => number_format($average, 1, '.', ''),
            'count' => $count,
            'distribution' => self::distribution($journey),
        ];
    }

    /**
     * How many reviews gave each rating, five stars first — the bars beside
     * the average.
     *
     * @return list<int>
     */
    private static function distribution(Journey $journey): array
    {
        $counts = $journey->publishedReviews()
            // The relation orders by publication date for the list; a
            // grouped count must drop that ordering, or MySQL rejects the
            // query for selecting a column it is not grouping by.
            ->reorder()
            ->selectRaw('rating, count(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $distribution = [];

        for ($rating = 5; $rating >= 1; $rating--) {
            $distribution[] = (int) ($counts[$rating] ?? 0);
        }

        return $distribution;
    }
}
