<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Filament\Resources\DriverResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

class EditDriver extends EditRecord
{
    protected static string $resource = DriverResource::class;

    /**
     * Delete and force-delete are offered, but DriverPolicy refuses both for
     * a driver who already appears on bookings, so Filament hides them for
     * exactly those drivers. The note on the delete button explains why
     * deactivation is the alternative.
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->modalDescription(__('admin.transportation.error_driver_has_history')),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['updated_by_admin_id'] = auth('admin')->id();

        return $data;
    }
}
