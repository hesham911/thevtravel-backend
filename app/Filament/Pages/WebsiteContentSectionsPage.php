<?php

namespace App\Filament\Pages;

use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Definitions\ContentSectionDefinition;
use App\Support\Content\Definitions\PageContentDefinition;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

class WebsiteContentSectionsPage extends Page
{
    protected string $view = 'filament.pages.website-content-sections-page';

    protected static ?string $slug = 'website-content-sections/{pageKey}';

    protected static bool $shouldRegisterNavigation = false;

    public string $pageKey = '';

    public static function canAccess(): bool
    {
        return auth('admin')->check() && auth('admin')->user()?->hasPermissionTo('content.view');
    }

    /**
     * The set of editable pages is the content definition registry, not a
     * list maintained here — an unknown key is one the project never
     * declared, so it 404s.
     */
    public function mount(string $pageKey): void
    {
        if (! app(ContentDefinitionRegistry::class)->has($pageKey)) {
            abort(404);
        }

        $this->pageKey = $pageKey;
    }

    public function getTitle(): string|Htmlable
    {
        return WebsiteContentPage::pageTitle(
            app(ContentDefinitionRegistry::class)->forPage($this->pageKey)
        );
    }

    /**
     * Website Content > {Page} > Sections — the last crumb is this screen,
     * so it is not a link.
     *
     * @return array<string|int, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            ...self::pageBreadcrumbs($this->pageKey),
            __('admin.cms.website_content_breadcrumb_sections'),
        ];
    }

    /**
     * The shared trail every screen under a Website Content page starts
     * with: Website Content > {Page}. The page crumb links here because this
     * screen is the page's context in the admin — Website Content has no
     * other per-page landing.
     *
     * @return array<string, string>
     */
    public static function pageBreadcrumbs(string $pageKey): array
    {
        $definition = app(ContentDefinitionRegistry::class)->forPage($pageKey);

        return [
            WebsiteContentPage::getUrl() => __('admin.cms.website_content_title'),
            self::getUrl(['pageKey' => $pageKey]) => self::pageLabel($definition),
        ];
    }

    /**
     * The URL for the "Sections" crumb of a screen below this one. It targets
     * the section list anchor of this same page-scoped screen, so it never
     * resolves to the global, unfiltered PageSection index.
     */
    public static function sectionsUrl(string $pageKey): string
    {
        return self::getUrl(['pageKey' => $pageKey]).'#sections';
    }

    /** The page's label from the content definitions, in the admin's locale. */
    public static function pageLabel(PageContentDefinition $definition): string
    {
        return app()->getLocale() === 'ar' ? $definition->labelAr : $definition->labelEn;
    }

    /** The section's label from the content definitions, in the admin's locale. */
    public static function sectionLabel(ContentSectionDefinition $definition): string
    {
        return app()->getLocale() === 'ar' ? $definition->labelAr : $definition->labelEn;
    }

    /**
     * Returns only sections whose section_key is currently in the active
     * definition. Legacy/removed sections stay in the database untouched and
     * are simply excluded here so they never appear as editable cards.
     *
     * @return Collection<int, PageSection>
     */
    public function getSections(): Collection
    {
        $registry = app(ContentDefinitionRegistry::class);

        $definedKeys = $registry->has($this->pageKey)
            ? array_map(
                fn ($s) => $s->sectionKey,
                $registry->forPage($this->pageKey)->orderedSections()
            )
            : [];

        return PageSection::forPageKey($this->pageKey)
            ->whereIn('section_key', $definedKeys)
            ->ordered()
            ->get();
    }

    public function getSectionTitle(PageSection $section): string
    {
        $locale = app()->getLocale();
        $dataTitle = $section->data['title'] ?? null;
        $title = is_array($dataTitle) ? ($dataTitle[$locale] ?? $dataTitle['en'] ?? null) : null;

        return filled($title) ? $title : ($section->label ?: Str::headline($section->section_key));
    }

    public function getEditUrl(PageSection $section): string
    {
        return EditPageSection::getUrl(['record' => $section]);
    }
}
