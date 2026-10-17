<?php

namespace App\Filament\Resources\BlogResource\Pages;

use App\Enums\ContentStatus;
use App\Filament\Resources\BlogResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditBlog extends EditRecord
{
    protected static string $resource = BlogResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->label(__('admin.cms.action_publish'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->record->status !== ContentStatus::Published
                    && BlogResource::canManagePublicationState())
                ->requiresConfirmation()
                ->action(function (): void {
                    if (! BlogResource::canManagePublicationState()) {
                        $this->denyPublicationStateChange();

                        return;
                    }

                    $this->record->update([
                        'status' => ContentStatus::Published,
                        'published_at' => $this->record->published_at ?? now(),
                        'updated_by_admin_id' => auth('admin')->id(),
                    ]);
                    Notification::make()->title(__('admin.cms.action_published'))->success()->send();
                    $this->refreshFormData(['status', 'published_at']);
                }),

            Action::make('archive')
                ->label(__('admin.cms.action_archive'))
                ->icon('heroicon-o-archive-box')
                ->color('warning')
                ->visible(fn (): bool => $this->record->status === ContentStatus::Published
                    && BlogResource::canManagePublicationState())
                ->requiresConfirmation()
                ->action(function (): void {
                    if (! BlogResource::canManagePublicationState()) {
                        $this->denyPublicationStateChange();

                        return;
                    }

                    $this->record->update([
                        'status' => ContentStatus::Archived,
                        'updated_by_admin_id' => auth('admin')->id(),
                    ]);
                    Notification::make()->title(__('admin.cms.action_archived'))->success()->send();
                    $this->refreshFormData(['status']);
                }),

            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['updated_by_admin_id'] = auth('admin')->id();

        // An admin with content.update but not content.publish may rewrite the
        // post, never move it between draft/published/archived. The stored
        // values win over whatever the payload carried.
        if (! BlogResource::canManagePublicationState()) {
            foreach (BlogResource::publicationStateAttributes() as $attribute) {
                $data[$attribute] = $this->record->getAttribute($attribute);
            }
        }

        return $data;
    }

    private function denyPublicationStateChange(): void
    {
        Notification::make()
            ->title(__('admin.cms.publication_state_unauthorized'))
            ->danger()
            ->send();
    }
}
