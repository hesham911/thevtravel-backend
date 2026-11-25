<?php

namespace App\Filament\Resources\JourneyDepartureResource\Pages;

use App\Filament\Resources\JourneyDepartureResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListJourneyDepartures extends ListRecords
{
    protected static string $resource = JourneyDepartureResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
