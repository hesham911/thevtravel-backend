<?php

namespace App\Filament\Resources\BlogResource\Pages;

use App\Enums\ContentStatus;
use App\Filament\Resources\BlogResource;
use Filament\Resources\Pages\CreateRecord;

class CreateBlog extends CreateRecord
{
    protected static string $resource = BlogResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by_admin_id'] = auth('admin')->id();
        $data['updated_by_admin_id'] = auth('admin')->id();

        // Without content.publish a new post can only be a draft, whatever the
        // payload asked for. The form disables these fields; this is the check
        // that actually holds, since a Livewire request can set any state.
        if (! BlogResource::canManagePublicationState()) {
            $data['status'] = ContentStatus::Draft->value;
            $data['published_at'] = null;
        }

        return $data;
    }
}
