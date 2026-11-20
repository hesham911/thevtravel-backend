<?php

namespace App\Support\Seo;

use App\Enums\ContentStatus;
use App\Models\Journey;
use App\Models\Page;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Localization\PublicLocales;

final class LocalizedSeo
{
    /** Shared paths are stored once; legacy translated paths remain untouched. */
    public static function path(Page|Journey $record): ?string
    {
        if ($record instanceof Journey && (blank($record->slug) || strpbrk($record->slug, '/\\?#') !== false || preg_match('/\s/', $record->slug))) {
            return null;
        }

        $path = $record instanceof Journey
            ? '/journeys/'.$record->slug
            : ($record->getTranslations('public_path')['en'] ?? null);

        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $path = '/'.ltrim(trim($path), '/');
        $path = preg_replace('#^/(?:'.implode('|', PublicLocales::all()).')(?:/|$)#', '/', $path);

        if (str_contains($path, '//') || str_contains($path, '..') || strpbrk($path, '?#\\:') !== false
            || preg_match('#^/(api|admin|assets|_nuxt|webhooks?|payments?|checkout|journey-review)(/|$)#i', $path)) {
            return null;
        }

        $path = rtrim($path, '/') ?: '/';

        if ($record instanceof Page && ! in_array($path, config('seo.public_page_paths', []), true)) {
            return null;
        }

        return $path;
    }

    public static function localizedPath(Page|Journey $record, string $locale): ?string
    {
        $path = self::path($record);

        if ($path === null) {
            return null;
        }

        if (! config('seo.localized_urls')) {
            return $path;
        }

        return '/'.(PublicLocales::supports($locale) ? $locale : 'en').($path === '/' ? '' : $path);
    }

    public static function url(Page|Journey $record, string $locale): ?string
    {
        $path = self::localizedPath($record, $locale);

        return $path === null ? null : rtrim((string) config('seo.public_base_url'), '/').$path;
    }

    public static function canonical(Page|Journey $record, string $locale): ?string
    {
        if (filled($record->canonical_url)) {
            return $record->canonical_url;
        }

        return self::url($record, self::hasContent($record, $locale) ? $locale : 'en');
    }

    public static function indexable(Page|Journey $record, string $locale): bool
    {
        return $record->status === ContentStatus::Published
            && (bool) ($record->is_indexable ?? true)
            && self::url($record, $locale) !== null
            && (! config('seo.localized_urls') || self::hasContent($record, $locale))
            && (blank($record->canonical_url) || $record->canonical_url === self::url($record, $locale));
    }

    /** @return array<string, string> */
    public static function alternates(Page|Journey $record): array
    {
        if (! config('seo.localized_urls')) {
            return [];
        }

        $urls = [];

        foreach (PublicLocales::all() as $locale) {
            if (self::indexable($record, $locale)) {
                $urls[$locale] = self::url($record, $locale);
            }
        }

        return $urls;
    }

    /** Eligibility reads raw stored translations, never Spatie's English fallback. */
    public static function hasContent(Page|Journey $record, string $locale): bool
    {
        if (! PublicLocales::supports($locale)) {
            return false;
        }

        if ($locale === 'en' || ! config('seo.localized_urls')) {
            return true;
        }

        if ($record instanceof Journey) {
            foreach (['title', 'short_description', 'overview'] as $field) {
                $values = $record->getTranslations($field);
                if (($field !== 'overview' || self::meaningful($values['en'] ?? null)) && ! self::meaningful($values[$locale] ?? null)) {
                    return false;
                }
            }

            return true;
        }

        foreach (['meta_title', 'meta_description'] as $field) {
            if (! self::meaningful($record->getTranslations($field)[$locale] ?? null)) {
                return false;
            }
        }

        $record->loadMissing('sections.items');
        $registry = app(ContentDefinitionRegistry::class);
        $definedKeys = $registry->has($record->key)
            ? array_map(fn ($section): string => $section->sectionKey, $registry->forPage($record->key)->orderedSections())
            : null;
        $found = false;

        foreach ($record->sections->where('status', ContentStatus::Published) as $section) {
            if ($definedKeys !== null && ! in_array($section->section_key, $definedKeys, true)) {
                continue;
            }
            if (! self::translatedPrimaryFields($section->data ?? [], $locale, $found)) {
                return false;
            }
            foreach ($section->items->where('status', ContentStatus::Published) as $item) {
                $data = ['title' => $item->getTranslations('title'), 'description' => $item->getTranslations('description'), ...($item->data ?? [])];
                if (! self::translatedPrimaryFields($data, $locale, $found)) {
                    return false;
                }
            }
        }

        return $found;
    }

    /** @param array<string|int, mixed> $data */
    private static function translatedPrimaryFields(array $data, string $locale, bool &$found): bool
    {
        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }
            if (in_array($key, ['title', 'subtitle', 'body', 'sub_body', 'description', 'heading', 'intro', 'question', 'answer'], true) && self::meaningful($value['en'] ?? null)) {
                if (self::languageNeutral($value['en'])) {
                    continue;
                }
                $found = true;
                if (! self::meaningful($value[$locale] ?? null)) {
                    return false;
                }
            } elseif (! self::translatedPrimaryFields($value, $locale, $found)) {
                return false;
            }
        }

        return true;
    }

    private static function languageNeutral(string $value): bool
    {
        $value = trim($value);

        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false
            || filter_var($value, FILTER_VALIDATE_URL) !== false
            || preg_match('/^\+?[0-9][0-9 ().-]{5,}[0-9]$/D', $value) === 1;
    }

    private static function meaningful(mixed $value): bool
    {
        return is_string($value) && trim(html_entity_decode(strip_tags($value))) !== '';
    }
}
