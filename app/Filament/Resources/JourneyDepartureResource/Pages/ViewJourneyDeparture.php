<?php

namespace App\Filament\Resources\JourneyDepartureResource\Pages;

use App\Filament\Resources\JourneyDepartureResource;
use App\Filament\Resources\JourneyDepartureResource\Actions\JourneyDepartureActions;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;

/**
 * One departure, as one workspace.
 *
 * The header used to carry eleven buttons in a row — every move anybody
 * could make on a departure, in no particular order, with the one an
 * operator actually wanted somewhere in the middle. A header like that is a
 * list of everything the software can do rather than a prompt to do the next
 * thing.
 *
 * Three decisions stay in front: put the bookings on it, record what it
 * cost, and declare that it ran. Those are the operation. Everything else is
 * occasional — a vehicle recorded by hand, a provider settled days later, a
 * confirmation, a cancellation — and sits behind one menu, where it is one
 * click away and not in the way.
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
            JourneyDepartureActions::assignBookings(),
            JourneyDepartureActions::recordCosts(),
            JourneyDepartureActions::complete(),

            ActionGroup::make([
                JourneyDepartureActions::payTransportationFee(),
                JourneyDepartureActions::payTourGuide(),
                JourneyDepartureActions::changeVehicle(),
                JourneyDepartureActions::confirm(),
                JourneyDepartureActions::clearReviewFlag(),
                JourneyDepartureActions::cancel(),
            ])
                ->label(__('admin.journey_departures.more_actions'))
                ->button()
                ->outlined(),
        ];
    }
}
