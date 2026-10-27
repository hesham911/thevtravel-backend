<?php

namespace App\Filament\Resources\TransportationBookingResource\Pages;

use App\Filament\Resources\TransportationBookingResource;
use App\Filament\Resources\TransportationBookingResource\Actions\TransportationBookingActions;
use App\Filament\Resources\TransportationBookingResource\Actions\TransportationCollectionActions;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * The booking's detail page: the whole request on one screen, with every
 * lifecycle move in the header.
 *
 * The same action definitions as the table row (see
 * TransportationBookingActions) so the two can never disagree about what is
 * allowed. There is no edit action because there is no edit form — the trip,
 * the price and the driver only ever change through a lifecycle action that
 * records why.
 */
class ViewTransportationBooking extends ViewRecord
{
    protected static string $resource = TransportationBookingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            TransportationBookingActions::whatsapp(),
            TransportationBookingActions::review(),
            TransportationBookingActions::confirm(),
            TransportationBookingActions::assignDriver(),
            TransportationBookingActions::complete(),
            TransportationCollectionActions::recordCollection(),
            TransportationCollectionActions::recordRefund(),
            TransportationBookingActions::editNotes(),
            TransportationBookingActions::cancel(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
