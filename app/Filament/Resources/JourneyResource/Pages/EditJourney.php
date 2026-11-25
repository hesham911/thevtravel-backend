<?php

namespace App\Filament\Resources\JourneyResource\Pages;

use App\Enums\ContentStatus;
use App\Filament\Resources\JourneyResource;
use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Services\Journeys\JourneyExtras;
use App\Services\Journeys\JourneyPublication;
use App\Support\Journeys\JourneyPreview;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditJourney extends EditRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    private bool $publishing = false;

    protected static string $resource = JourneyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label(__('journey_setup.public_preview'))
                ->url(fn (): string => rtrim(config('seo.public_base_url'), '/').'/en/journeys/'.rawurlencode($this->record->slug).'?preview_token='.rawurlencode(JourneyPreview::issue($this->record)))
                ->openUrlInNewTab(),
            Action::make('publish')
                ->label(__('admin.cms.action_publish'))
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn (): bool => $this->record->status !== ContentStatus::Published
                    && JourneyResource::canManagePublicationState())
                ->requiresConfirmation()
                ->action(function (): void {
                    if (! JourneyResource::canManagePublicationState()) {
                        $this->denyPublicationStateChange();

                        return;
                    }

                    app(JourneyPublication::class)->assertReady($this->record);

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
                    && JourneyResource::canManagePublicationState())
                ->requiresConfirmation()
                ->action(function (): void {
                    if (! JourneyResource::canManagePublicationState()) {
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

    protected function mutateFormDataBeforeFill(array $data): array
    {
        // A journey configured before the cost list existed still has its
        // three original costs in columns. They are shown as the rows they
        // now are, so the owner opens one list however the journey was set
        // up, and the columns themselves are left alone.
        if (($data['operating_cost_items'] ?? null) === null) {
            $data['operating_cost_items'] = [];
            foreach (['permit_cost_per_traveler_egp' => 'per_traveler', 'meal_cost_per_traveler_egp' => 'per_traveler', 'guide_cost_egp' => 'per_departure'] as $column => $basis) {
                $data['operating_cost_items'][] = [
                    'key' => $column,
                    'label' => ['en' => __('admin.journey_pricing.field_'.$column, [], 'en')],
                    'cost_egp' => $data[$column] ?? null,
                    'basis' => $basis,
                    'applicability' => 'both',
                    'enabled' => true,
                ];
            }
        }

        $data['expense_editor'] = app(JourneyExtras::class)->editorRows($data);

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = JourneyResource::applyExpenseEditor($data);

        if (! auth('admin')->user()?->can('update', JourneyPricingSetting::class)) {
            $data = array_diff_key($data, array_flip(Journey::PRICING_COLUMNS));
        }

        $this->publishing = ($data['status'] ?? null) === ContentStatus::Published->value && $this->record->status !== ContentStatus::Published;
        $data['updated_by_admin_id'] = auth('admin')->id();

        // An admin with content.update but not content.publish may rewrite the
        // journey, never move it between draft/published/archived. The stored
        // values win over whatever the payload carried.
        if (! JourneyResource::canManagePublicationState()) {
            foreach (JourneyResource::publicationStateAttributes() as $attribute) {
                $data[$attribute] = $this->record->getAttribute($attribute);
            }
        }

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->publishing) {
            app(JourneyPublication::class)->assertReady($this->record->fresh());
        }
    }

    private function denyPublicationStateChange(): void
    {
        Notification::make()
            ->title(__('admin.cms.publication_state_unauthorized'))
            ->danger()
            ->send();
    }
}
