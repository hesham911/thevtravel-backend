<?php

namespace App\Filament\Resources\JourneyBookingResource\Pages;

use App\Actions\Journeys\CreateJourneyBooking as CreateJourneyBookingAction;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyBookingResource;
use App\Models\Admin;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Taking a booking by hand, for a customer who phoned.
 *
 * It does not create the record itself: it hands the form to the same
 * action a guest's request goes through, so the price is calculated the
 * same way, the reference and review token are allocated the same way, and
 * a booking taken on the phone is indistinguishable from one taken on the
 * website except for the `source` that says which it was.
 */
class CreateJourneyBooking extends CreateRecord
{
    protected static string $resource = JourneyBookingResource::class;

    /** @param  array<string, mixed>  $data */
    protected function handleRecordCreation(array $data): Model
    {
        $admin = auth('admin')->user();

        if (! $admin instanceof Admin) {
            throw ValidationException::withMessages([
                'journey_id' => __('admin.journey_bookings.error_unauthorized'),
            ]);
        }

        try {
            return app(CreateJourneyBookingAction::class)->handle([
                ...$data,
                // The repeater hands over rows of ['age' => n]; the action
                // reads exactly that shape.
                'children' => array_values($data['children'] ?? []),
            ], $admin);
        } catch (JourneyBookingException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            throw ValidationException::withMessages(['data.travel_date' => $exception->getMessage()]);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
