<?php

namespace App\Support\Localization;

/**
 * Two things the interface kept getting wrong about language.
 *
 * Joining a list. The separator between items is part of the language, not
 * part of the sentence: Arabic writes `، ` and English writes `, `. One of
 * the two was hard-coded into English strings, so an English administrator
 * read "Microbus and driver، Missing markup" and reasonably took it for
 * corrupted text. It comes from a translation key now, so each language
 * supplies its own — and an empty item is dropped rather than contributing a
 * separator with nothing after it.
 *
 * Reading a translated name. A label stored per language is shown in the
 * language the panel is in, falling back to the default content language and
 * then to whatever the row actually has. A name is never shown as a blank or
 * as a technical key while any language holds a word for it.
 */
class LocalizedText
{
    /**
     * One list, in the current language's punctuation. Blank items are
     * dropped: a row the owner has not finished naming contributes nothing
     * rather than an empty slot.
     *
     * @param  iterable<mixed>  $items
     */
    public static function list(iterable $items): string
    {
        $values = [];

        foreach ($items as $item) {
            $value = trim((string) $item);

            if ($value !== '') {
                $values[] = $value;
            }
        }

        return implode(self::separator(), array_values(array_unique($values)));
    }

    /** The current language's list separator, including its trailing space. */
    public static function separator(): string
    {
        $separator = __('admin.list_separator');

        return is_string($separator) && $separator !== 'admin.list_separator' ? $separator : ', ';
    }

    /**
     * A name held per language, in the language to show it in.
     *
     * Accepts the single string older records store, so a historical label
     * that was never translated is returned exactly as it was written rather
     * than being replaced by anything current.
     *
     * @param  array<string, mixed>|string|null  $label
     */
    public static function pick(array|string|null $label, ?string $default = null): ?string
    {
        if (is_string($label)) {
            return $label === '' ? $default : $label;
        }

        if (! is_array($label)) {
            return $default;
        }

        foreach ([app()->getLocale(), PublicLocales::default()] as $locale) {
            if (filled($label[$locale] ?? null)) {
                return (string) $label[$locale];
            }
        }

        foreach ($label as $value) {
            if (is_string($value) && filled($value)) {
                return $value;
            }
        }

        return $default;
    }
}
