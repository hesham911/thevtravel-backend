<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Filament\Resources\DriverResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * The driver's details, with their trips and — for anyone who may read the
 * books — their financial history underneath as relation managers.
 *
 * The monthly statement is a separate page rather than another section here:
 * it is a period's worth of figures with settlement actions on it, and
 * mixing that into a record page would make both harder to read.
 */
class ViewDriver extends ViewRecord
{
    protected static string $resource = DriverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DriverResource::statementsAction()->record($this->getRecord()),
            EditAction::make(),
        ];
    }
}
