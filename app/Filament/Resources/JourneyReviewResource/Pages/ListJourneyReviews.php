<?php

namespace App\Filament\Resources\JourneyReviewResource\Pages;

use App\Filament\Resources\JourneyReviewResource;
use App\Models\JourneyReview;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

/**
 * The moderation queue, holding both kinds of review: the ones customers
 * send in through their booking's review link, and the ones the company
 * writes up itself for a journey that ran before the link existed.
 */
class ListJourneyReviews extends ListRecords
{
    protected static string $resource = JourneyReviewResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('admin.journey_reviews.action_create'))
                ->visible(fn (): bool => (bool) auth('admin')->user()?->can('create', JourneyReview::class)),
        ];
    }
}
