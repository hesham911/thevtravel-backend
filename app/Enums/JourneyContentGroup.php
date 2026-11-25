<?php

namespace App\Enums;

/**
 * Which of a journey's four ordered card lists a journey_content_items row
 * belongs to. The lists share one table because they share one shape — an
 * icon, a title and a line of text in display order — and the itinerary
 * alone adds a time label.
 */
enum JourneyContentGroup: string
{
    /** The Overview tab's feature cards. */
    case Feature = 'feature';

    /** The Itinerary tab's timeline stops; these carry `time_label`. */
    case ItineraryStop = 'itinerary_stop';

    /** The Included tab's entries. */
    case Included = 'included';

    case Excluded = 'excluded';

    /** The Good to know tab's practical-information entries. */
    case GoodToKnow = 'good_to_know';

    public function usesTimeLabel(): bool
    {
        return $this === self::ItineraryStop;
    }
}
