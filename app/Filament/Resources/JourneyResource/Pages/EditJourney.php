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
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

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
                // The frontend this installation is paired with, never the
                // SEO indexing domain — see config('journeys.preview_base_url').
                // A preview token is signed with this APP_KEY and the journey
                // is usually unpublished, so a link to production would both
                // fail there and hand it a draft slug and a signed token.
                ->url(fn (): string => rtrim((string) config('journeys.preview_base_url'), '/')
                    .'/en/journeys/'.rawurlencode($this->record->slug)
                    .'?preview_token='.rawurlencode(JourneyPreview::issue($this->record)))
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

                    // Rechecked here, against the record as it stands now —
                    // not against what the readiness panel said when the page
                    // was drawn. A cover photo deleted in another tab, or a
                    // policy withdrawn while this form sat open, is caught at
                    // the moment the button is pressed.
                    if (! $this->refusePublicationIfNotReady()) {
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
        if (! $this->publishing) {
            return;
        }

        // The other way a journey is published: Status set to Published on
        // the form and saved. The notification names the reason the same way
        // the Publish button does, and assertReady() — which throws, rolling
        // the save back inside this page's transaction — is still what
        // decides it. Without the throw the status would stay saved.
        $journey = $this->record->fresh();

        if (($readiness = app(JourneyPublication::class)->readiness($journey)) !== []) {
            $this->notifyPublicationRefused($readiness);
        }

        app(JourneyPublication::class)->assertReady($journey);
    }

    /**
     * Publishes only if the saved journey is ready, and says why not if it is
     * not. Returns whether the caller may go on.
     *
     * assertReady() is the authority either way: it runs even once the
     * readiness list has come back empty, so a refusal is never decided by
     * the thing that drew the message.
     */
    private function refusePublicationIfNotReady(): bool
    {
        $journey = $this->record->fresh();
        $publication = app(JourneyPublication::class);

        if (($readiness = $publication->readiness($journey)) !== []) {
            $this->notifyPublicationRefused($readiness);

            return false;
        }

        try {
            $publication->assertReady($journey);
        } catch (ValidationException) {
            $this->notifyPublicationRefused($publication->readiness($journey));

            return false;
        }

        return true;
    }

    /**
     * The reason a refused publication gives, on the screen and staying there
     * until it is dismissed.
     *
     * A validation exception alone was not enough. Thrown from a header
     * action it is keyed to `data.status`, a field inside the Publication
     * panel on another tab, with the confirmation modal still open over it —
     * so an owner saw a dialog that did nothing and no message at all.
     *
     * @param  list<array{heading: string, where: string, items: list<string>}>  $readiness
     */
    private function notifyPublicationRefused(array $readiness): void
    {
        $lines = [];
        foreach ($readiness as $group) {
            $lines[] = '<strong>'.e($group['heading']).'</strong><br>'
                .e(implode(', ', $group['items'])).'<br>'
                .'<em>'.e(__('journey_setup.readiness_where', ['where' => $group['where']])).'</em>';
        }

        Notification::make()
            ->title(__('journey_setup.publication_refused'))
            ->body(new HtmlString(implode('<br><br>', $lines)))
            ->danger()
            ->persistent()
            ->send();
    }

    private function denyPublicationStateChange(): void
    {
        Notification::make()
            ->title(__('admin.cms.publication_state_unauthorized'))
            ->danger()
            ->send();
    }
}
