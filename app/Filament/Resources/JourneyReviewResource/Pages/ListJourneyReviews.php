<?php

namespace App\Filament\Resources\JourneyReviewResource\Pages;

use App\Filament\Resources\JourneyReviewResource;
use Filament\Resources\Pages\ListRecords;

/**
 * The moderation queue. There is no create action: reviews arrive from
 * customers through their booking's review link and from nowhere else.
 */
class ListJourneyReviews extends ListRecords
{
    protected static string $resource = JourneyReviewResource::class;
}
