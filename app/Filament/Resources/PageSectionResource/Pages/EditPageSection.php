<?php

namespace App\Filament\Resources\PageSectionResource\Pages;

use App\Filament\Pages\WebsiteContentPage;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionResource;
use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Definitions\Exceptions\MissingContentDefinitionException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditPageSection extends EditRecord
{
    protected static string $resource = PageSectionResource::class;

    /**
     * A page_sections row whose section_key has since been removed from the
     * ContentDefinitionRegistry has no form to build, so mounting it would
     * otherwise fail. The row is left in the database exactly as it is — it is
     * only made non-editable — and the admin is returned to Website Content
     * with a notice rather than a 500.
     */
    public function mount(int|string $record): void
    {
        try {
            parent::mount($record);
        } catch (MissingContentDefinitionException) {
            $this->redirectWithLegacyNotice();

            return;
        }

        $section = $this->getRecord();
        $page = $section?->page;

        if ($page === null || ! app(ContentDefinitionRegistry::class)->hasSection($page->key, $section->section_key)) {
            $this->redirectWithLegacyNotice();
        }
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    /**
     * Website Content > {Page} > Sections > {Section}, resolved from the
     * record's own Page relation and the content definitions — never from
     * the referrer — so a directly opened edit URL gets the same trail as
     * one reached through Website Content. The resource's default trail is
     * deliberately not used: it links to the global PageSection index,
     * which mixes every page's sections together.
     *
     * A record whose page or section is no longer defined (mount() is
     * already redirecting it away) falls back to Filament's default.
     *
     * @return array<string|int, string>
     */
    public function getBreadcrumbs(): array
    {
        $section = $this->getRecord();
        $page = $section instanceof PageSection ? $section->page : null;

        if ($page === null || ! app(ContentDefinitionRegistry::class)->hasSection($page->key, $section->section_key)) {
            return parent::getBreadcrumbs();
        }

        $sectionDefinition = app(ContentDefinitionRegistry::class)->forSection($page->key, $section->section_key);

        return [
            ...WebsiteContentSectionsPage::pageBreadcrumbs($page->key),
            WebsiteContentSectionsPage::sectionsUrl($page->key) => __('admin.cms.website_content_breadcrumb_sections'),
            WebsiteContentSectionsPage::sectionLabel($sectionDefinition),
        ];
    }

    /**
     * Cancel returns to the page-scoped sections screen instead of
     * Filament's default (browser history, else the global index).
     */
    protected function getCancelFormAction(): Action
    {
        $pageKey = $this->getRecord()->page?->key;

        if ($pageKey === null) {
            return parent::getCancelFormAction();
        }

        return parent::getCancelFormAction()
            ->alpineClickHandler(null)
            ->url(WebsiteContentSectionsPage::getUrl(['pageKey' => $pageKey]));
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['updated_by_admin_id'] = auth('admin')->id();

        return $data;
    }

    private function redirectWithLegacyNotice(): void
    {
        Notification::make()
            ->title(__('admin.cms.legacy_section_title'))
            ->body(__('admin.cms.legacy_section_body'))
            ->warning()
            ->send();

        $this->redirect(WebsiteContentPage::getUrl());
    }
}
