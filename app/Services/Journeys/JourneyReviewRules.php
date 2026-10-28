<?php

namespace App\Services\Journeys;

/**
 * What a customer review must look like, in one place.
 *
 * The frontend shows these limits as it types and the API enforces them, so
 * they are stated once here rather than twice in two applications that can
 * drift apart. The review page reads them from the booking context it is
 * served (see JourneyReviewContextResource), which is what keeps the
 * character counter honest.
 */
final class JourneyReviewRules
{
    /**
     * Short enough that a sentence passes, long enough that "Great" does
     * not: a review nobody can learn anything from is not worth asking a
     * customer to write.
     */
    public const COMMENT_MINIMUM = 15;

    public const COMMENT_MAXIMUM = 1500;

    public const RATING_MINIMUM = 1;

    public const RATING_MAXIMUM = 5;

    /** @return array<string, int> */
    public static function toArray(): array
    {
        return [
            'comment_minimum' => self::COMMENT_MINIMUM,
            'comment_maximum' => self::COMMENT_MAXIMUM,
            'rating_minimum' => self::RATING_MINIMUM,
            'rating_maximum' => self::RATING_MAXIMUM,
        ];
    }
}
