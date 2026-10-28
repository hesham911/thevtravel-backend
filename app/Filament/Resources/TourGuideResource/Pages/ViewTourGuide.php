<?php

namespace App\Filament\Resources\TourGuideResource\Pages;

use App\Filament\Resources\TourGuideResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * A guide's profile, with the journeys they have worked underneath it.
 *
 * Their financial history is those journeys: each carries the fee agreed
 * for it and whether it has been paid, which is the whole of what the
 * company owes a guide.
 */
class ViewTourGuide extends ViewRecord
{
    protected static string $resource = TourGuideResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
