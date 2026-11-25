<?php

namespace App\Filament\Resources\JourneyDepartureResource\Pages;

use App\Actions\Journeys\CreateJourneyDeparture as CreateJourneyDepartureAction;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Filament\Resources\JourneyDepartureResource;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyDeparture;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Opens a departure through the domain action rather than by saving the
 * form's model.
 *
 * The reference, the status and every cost column are kept out of
 * `$fillable` precisely so a request payload cannot set them, and the action
 * is the one place allowed to write them. Routing the create through it also
 * means the published-journey and past-date rules hold here exactly as they
 * would for any other caller.
 */
class CreateJourneyDeparture extends CreateRecord
{
    protected static string $resource = JourneyDepartureResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $admin = auth('admin')->user();

        if (! $admin instanceof Admin) {
            throw ValidationException::withMessages([
                'journey_id' => __('admin.journey_departures.error_unauthorized'),
            ]);
        }

        $journey = Journey::query()->findOrFail($data['journey_id']);

        try {
            return app(CreateJourneyDepartureAction::class)->handle(
                $admin,
                $journey,
                $data['departure_date'],
                $data['notes'] ?? null,
            );
        } catch (JourneyDepartureException|JourneyBookingException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            // Reported against the field the operator can actually fix,
            // rather than as a flash they have to map back onto the form.
            throw ValidationException::withMessages([
                'departure_date' => $exception->getMessage(),
            ]);
        }
    }

    protected function getRedirectUrl(): string
    {
        /** @var JourneyDeparture $record */
        $record = $this->getRecord();

        // Straight to the departure, because the next thing an operator
        // wants is to put bookings on it.
        return JourneyDepartureResource::getUrl('view', ['record' => $record]);
    }
}
