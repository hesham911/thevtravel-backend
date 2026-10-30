<?php

namespace App\Filament\Resources\DriverResource\Pages;

use App\Filament\Resources\DriverResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;

/**
 * The driver's details, with their trips and — for anyone who may read the
 * books — their financial history in sibling tabs.
 *
 * The monthly statement is a separate page rather than another section here:
 * it is a period's worth of figures with settlement actions on it, and
 * mixing that into a record page would make both harder to read.
 */
class ViewDriver extends ViewRecord
{
    protected static string $resource = DriverResource::class;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return __('admin.view_tabs.overview');
    }

    public function getRelationManagersContentComponent(): Component
    {
        $component = parent::getRelationManagersContentComponent();

        if ($component instanceof Tabs) {
            $component->scrollable(false);
        }

        return $component;
    }

    protected function getHeaderActions(): array
    {
        return [
            DriverResource::statementsAction()->record($this->getRecord()),
            EditAction::make(),
        ];
    }
}
