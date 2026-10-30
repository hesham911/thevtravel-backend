<?php

namespace App\Filament\Resources\TourGuideResource\Pages;

use App\Filament\Resources\TourGuideResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;

/**
 * A guide's profile, with their journeys in a sibling tab.
 *
 * Their financial history is those journeys: each carries the fee agreed
 * for it and whether it has been paid, which is the whole of what the
 * company owes a guide.
 */
class ViewTourGuide extends ViewRecord
{
    protected static string $resource = TourGuideResource::class;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return __('admin.view_tabs.profile');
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
            EditAction::make(),
        ];
    }
}
