<?php

namespace App\Support\Content\Forms;

use App\Support\Localization\PublicLocales;
use Closure;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;

/**
 * One tab per public content locale, each holding that language's fields
 * and nothing else.
 *
 * Replaces the side-by-side "(English) / (عربي)" field pairs for the
 * screens that opt into it (see PageContentDefinition::$localeTabs), so an
 * editor working in one language sees one set of fields instead of one per
 * language at once. Shared, non-translatable settings — icons, ordering,
 * status, media, link targets — stay outside the tabs and are stored once.
 *
 * Every tab's panel is rendered up front (no deferred loading), which is
 * what makes switching tabs non-destructive: each language's inputs stay
 * mounted in the Livewire component, so unsaved text typed in one language
 * is still there after visiting another, and a validation error inside an
 * inactive tab is already in the DOM for Filament to reveal.
 */
final class LocaleTabs
{
    /**
     * @param  string  $key  Distinguishes one tab set from another on the same form
     *                       (Livewire needs a stable, unique id per component).
     * @param  Closure(string $locale): array<int, mixed>  $componentsForLocale
     */
    public static function make(string $key, Closure $componentsForLocale): Tabs
    {
        $tabs = [];

        foreach (PublicLocales::content() as $locale) {
            $tabs[] = Tab::make(self::tabLabel($locale))
                ->key("{$key}_{$locale}")
                ->schema($componentsForLocale($locale))
                ->columns(1);
        }

        return Tabs::make($key)
            ->tabs($tabs)
            ->columnSpanFull();
    }

    /**
     * The language in its own name, so the tab reads the same whichever
     * locale the admin panel itself is in, with the code kept alongside it —
     * a validation message naming "Title (Français)" has to be findable at a
     * glance among the language tabs.
     */
    public static function tabLabel(string $locale): string
    {
        return PublicLocales::nativeName($locale).' ('.strtoupper($locale).')';
    }
}
