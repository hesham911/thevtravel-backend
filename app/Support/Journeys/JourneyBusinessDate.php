<?php

namespace App\Support\Journeys;

use Illuminate\Support\Carbon;

/** The operating calendar for date-only Journey scheduling, separate from UTC event timestamps. */
class JourneyBusinessDate
{
    public static function today(): Carbon
    {
        return now(config('journeys.operational_timezone'))->startOfDay();
    }
}
