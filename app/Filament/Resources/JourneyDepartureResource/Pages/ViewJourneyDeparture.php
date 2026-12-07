<?php

namespace App\Filament\Resources\JourneyDepartureResource\Pages;

use App\Filament\Resources\JourneyDepartureResource;
use App\Filament\Resources\JourneyDepartureResource\Actions\JourneyDepartureActions;
use Filament\Resources\Pages\ViewRecord;

/**
 * One departure, with every operational decision still open to it in the
 * header.
 *
 * The buttons are the same definitions the table row uses, so the two can
 * never offer different rules, and each hides itself when the administrator
 * may not use it or the departure is past the point where it applies.
 */
class ViewJourneyDeparture extends ViewRecord
{
    protected static string $resource = JourneyDepartureResource::class;

    protected function getHeaderActions(): array
    {
        return [
            JourneyDepartureActions::assignBooking(),
            JourneyDepartureActions::changeVehicle(),
            JourneyDepartureActions::assignDriver(),
            JourneyDepartureActions::assignTourGuide(),
            JourneyDepartureActions::confirm(),
            JourneyDepartureActions::payTourGuide(),
            JourneyDepartureActions::payTransportationFee(),
            JourneyDepartureActions::recordExpense(),
            JourneyDepartureActions::complete(),
            JourneyDepartureActions::clearReviewFlag(),
            JourneyDepartureActions::cancel(),
        ];
    }
}
