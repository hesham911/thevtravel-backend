<?php

namespace App\Filament\Resources\JourneyResource\Pages;

use App\Enums\ContentStatus;
use App\Filament\Resources\JourneyResource;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use Filament\Resources\Pages\CreateRecord;

class CreateJourney extends CreateRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    protected static string $resource = JourneyResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = JourneyResource::applyExpenseEditor($data);

        if (! auth('admin')->user()?->can('update', JourneyPricingSetting::class)) {
            $data = array_diff_key($data, array_flip(Journey::PRICING_COLUMNS));
        }

        $data['created_by_admin_id'] = auth('admin')->id();
        $data['updated_by_admin_id'] = auth('admin')->id();

        // Without content.publish a new journey can only be a draft, whatever
        // the payload asked for. The form disables these fields; this is the
        // check that actually holds, since a Livewire request can set any
        // state.
        if (! JourneyResource::canManagePublicationState()) {
            $data['status'] = ContentStatus::Draft->value;
            $data['published_at'] = null;
        }

        $data['status'] = ContentStatus::Draft->value;
        $data['published_at'] = null;

        return $data;
    }
}
