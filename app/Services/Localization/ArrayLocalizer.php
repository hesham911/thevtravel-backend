<?php

namespace App\Services\Localization;

use App\Support\Localization\PublicLocales;

/**
 * Resolves translation-map leaves — {"en": ..., "fr": ..., "zh": ...} and
 * any other key PublicLocales::stored() knows — inside arbitrarily nested
 * arrays (e.g. the PageSection `data` column) down to a single scalar for
 * the current request locale, recursing through lists and objects alike.
 *
 * A locale whose value is missing or blank falls through to the fallback
 * locale and then to the first filled value in the map, so a translation an
 * admin has not written yet shows the English copy rather than an empty
 * page.
 */
class ArrayLocalizer
{
    /** @param  array<mixed>  $data */
    public function localize(array $data, ?string $locale = null, ?string $fallbackLocale = null): array
    {
        $locale ??= app()->getLocale();
        $fallbackLocale ??= config('app.fallback_locale', 'en');

        /** @var array<mixed> */
        return $this->resolve($data, $locale, $fallbackLocale);
    }

    private function resolve(mixed $value, string $locale, string $fallbackLocale): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value) && $this->hasLocaleKeys($value)) {
            return $this->pickTranslation($value, $locale, $fallbackLocale);
        }

        return array_map(fn (mixed $item): mixed => $this->resolve($item, $locale, $fallbackLocale), $value);
    }

    /**
     * The requested locale, then the fallback, then the first filled value —
     * `reset()` as a last resort keeps the old behavior for a map whose
     * every value is blank.
     *
     * @param  array<mixed>  $translations
     */
    private function pickTranslation(array $translations, string $locale, string $fallbackLocale): mixed
    {
        foreach ([$locale, $fallbackLocale] as $candidate) {
            if (filled($translations[$candidate] ?? null)) {
                return $translations[$candidate];
            }
        }

        foreach ($translations as $translation) {
            if (filled($translation)) {
                return $translation;
            }
        }

        return reset($translations);
    }

    /** @param  array<mixed>  $value */
    private function hasLocaleKeys(array $value): bool
    {
        foreach (array_keys($value) as $key) {
            if (PublicLocales::isStoredLocale($key)) {
                return true;
            }
        }

        return false;
    }
}
