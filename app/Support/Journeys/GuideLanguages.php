<?php

namespace App\Support\Journeys;

use Locale;

/**
 * The languages a journey's guide can lead in.
 *
 * Deliberately not PublicLocales: those are the languages the *website* is
 * written in, and the two are independent — a journey guided in Spanish is
 * perfectly normal on a site that is not served in Spanish, and a site
 * language nobody guides in must not appear as if it were offered.
 *
 * Stored as ISO 639-1 codes, so the name is never written down in six
 * languages: it is resolved per request through intl, which already knows
 * that "en" reads as "English", "anglais", "Englisch", "английский" and
 * "英语".
 */
final class GuideLanguages
{
    /**
     * The codes an admin may choose from. A short, deliberate list of the
     * languages this operator actually guides in, rather than every ISO
     * code in existence.
     *
     * @var list<string>
     */
    private const SUPPORTED = ['en', 'ar', 'fr', 'de', 'ru', 'zh', 'es', 'it', 'pt', 'nl', 'ja', 'ko', 'pl', 'tr'];

    /** @return list<string> */
    public static function supported(): array
    {
        return self::SUPPORTED;
    }

    public static function supports(mixed $code): bool
    {
        return is_string($code) && in_array($code, self::SUPPORTED, strict: true);
    }

    /**
     * code => name, for a Filament multi-select. Named in the locale given
     * (the admin's own, by default) so an Arabic panel lists them in Arabic.
     *
     * @return array<string, string>
     */
    public static function options(?string $displayLocale = null): array
    {
        $displayLocale ??= app()->getLocale();

        $options = [];

        foreach (self::SUPPORTED as $code) {
            $options[$code] = self::name($code, $displayLocale);
        }

        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    /**
     * The language's name in the given locale, capitalised the way a label
     * is. intl returns "anglais" / "англи́йский" lowercase in the locales
     * that write them that way; the first letter is raised so the name reads
     * as a label at the start of a list, and scripts without letter case
     * (Chinese, Arabic) are unaffected.
     */
    public static function name(string $code, ?string $displayLocale = null): string
    {
        $displayLocale ??= app()->getLocale();

        $name = Locale::getDisplayLanguage($code, $displayLocale);

        if ($name === '' || $name === $code) {
            return strtoupper($code);
        }

        return mb_strtoupper(mb_substr($name, 0, 1)).mb_substr($name, 1);
    }

    /**
     * Resolves a journey's stored codes to names in the request locale,
     * dropping anything that is no longer a supported code so a value left
     * behind by an edit can never be displayed.
     *
     * @return list<array{code: string, name: string}>
     */
    public static function resolve(mixed $codes, ?string $displayLocale = null): array
    {
        if (! is_array($codes)) {
            return [];
        }

        $resolved = [];

        foreach ($codes as $code) {
            if (self::supports($code) && ! array_key_exists($code, $resolved)) {
                $resolved[$code] = ['code' => $code, 'name' => self::name($code, $displayLocale)];
            }
        }

        return array_values($resolved);
    }
}
