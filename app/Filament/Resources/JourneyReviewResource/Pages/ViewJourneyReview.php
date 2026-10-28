<?php

namespace App\Filament\Resources\JourneyReviewResource\Pages;

use App\Filament\Resources\JourneyReviewResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * One review, with the moderator's decisions in the header.
 *
 * There is no edit page and no edit action: the rating and the comment are
 * the customer's own words, and nothing in this application rewrites them.
 */
class ViewJourneyReview extends ViewRecord
{
    protected static string $resource = JourneyReviewResource::class;

    protected function getHeaderActions(): array
    {
        return [
            JourneyReviewResource::managePhotos(),
            JourneyReviewResource::publish(),
            JourneyReviewResource::hide(),
            JourneyReviewResource::reject(),
        ];
    }
}
