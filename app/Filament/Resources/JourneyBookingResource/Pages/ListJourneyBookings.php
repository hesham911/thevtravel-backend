<?php

namespace App\Filament\Resources\JourneyBookingResource\Pages;

use App\Filament\Resources\JourneyBookingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListJourneyBookings extends ListRecords
{
    protected static string $resource = JourneyBookingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Taking a booking over the phone, through the same action and
            // the same pricing a guest's request runs through.
            CreateAction::make(),
        ];
    }
}
