<?php

namespace App\Filament\Resources\JourneyReviewResource\Pages;

use App\Actions\Journeys\CreateAdminJourneyReview;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyReviewResource;
use App\Models\Admin;
use App\Models\JourneyReview;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * A moderator writing a review themselves — for a journey that ran before
 * this system did, or a customer who said their piece over the phone.
 *
 * The record is created by CreateAdminJourneyReview rather than by
 * Filament's own save, so the authorship, the status and the activity entry
 * are decided in one place for every caller. Photographs are uploaded by
 * the form straight into the review's own private collection; attaching and
 * releasing them stays a separate decision on the view page, exactly as it
 * is for a customer's review.
 */
class CreateJourneyReview extends CreateRecord
{
    protected static string $resource = JourneyReviewResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $admin = auth('admin')->user();

        if (! $admin instanceof Admin) {
            throw JourneyBookingException::unauthorized();
        }

        try {
            return app(CreateAdminJourneyReview::class)->handle($admin, $data);
        } catch (JourneyBookingException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            throw $exception;
        }
    }

    protected function getRedirectUrl(): string
    {
        /** @var JourneyReview $record */
        $record = $this->getRecord();

        return static::getResource()::getUrl('view', ['record' => $record]);
    }
}
