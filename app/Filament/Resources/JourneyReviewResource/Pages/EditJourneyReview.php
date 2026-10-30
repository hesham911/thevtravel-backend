<?php

namespace App\Filament\Resources\JourneyReviewResource\Pages;

use App\Filament\Resources\JourneyReviewResource;
use App\Models\JourneyReview;
use Filament\Resources\Pages\EditRecord;

/**
 * Editing a review the company wrote itself.
 *
 * Reachable only for an admin-written review — JourneyReviewPolicy::update
 * refuses a customer's, and the resource offers no edit action for one. A
 * customer's rating and comment are their own words: moderation decides
 * whether they are shown, never what they say.
 */
class EditJourneyReview extends EditRecord
{
    protected static string $resource = JourneyReviewResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        /** @var JourneyReview $review */
        $review = $this->getRecord();

        abort_unless($review->isAdminAuthored(), 403);
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
