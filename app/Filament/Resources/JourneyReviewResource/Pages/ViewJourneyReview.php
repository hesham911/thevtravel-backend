<?php

namespace App\Filament\Resources\JourneyReviewResource\Pages;

use App\Filament\Resources\JourneyReviewResource;
use Filament\Resources\Pages\ViewRecord;

/**
 * One review, with the moderator's decisions in the header.
 *
 * Two of them, kept apart: publish/hide/reject decides whether the WORDS
 * appear on the Reviews tab, and release/withhold decides whether the
 * PHOTOGRAPHS appear in Traveler Moments. Either may be set without the
 * other.
 *
 * Editing is offered only for a review the company wrote itself — a
 * customer's rating and comment are their own words and have no form field
 * anywhere in this resource.
 */
class ViewJourneyReview extends ViewRecord
{
    protected static string $resource = JourneyReviewResource::class;

    protected function getHeaderActions(): array
    {
        return [
            JourneyReviewResource::edit(),
            JourneyReviewResource::managePhotos(),
            JourneyReviewResource::publish(),
            JourneyReviewResource::hide(),
            JourneyReviewResource::reject(),
            JourneyReviewResource::releasePhotos(),
            JourneyReviewResource::withholdPhotos(),
        ];
    }
}
