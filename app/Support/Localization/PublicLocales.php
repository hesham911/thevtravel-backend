<?php

namespace App\Support\Localization;

/**
 * The locales the public site is served in, and the one used when a request
 * asks for none.
 *
 * Single source of truth for anything that has to enumerate public locales
 * rather than merely react to the active one — request locale negotiation
 * (SetPublicLocale), the SEO layer's hreflang alternates, and the Website
 * Content language tabs all read it, so a page can never advertise or edit
 * a language the API does not serve. Generic core: it describes the
 * application's language surface, not any particular page or product.
 */
class PublicLocales
{
    /**
     * Every locale the API will answer in: the six public content
     * languages plus the starter kit's Arabic, which keeps being served
     * from the content already written in it. Ordered — callers that
     * serialize locales stay deterministic.
     *
     * @var list<string>
     */
    private const SUPPORTED = ['ar', 'en', 'fr', 'de', 'ru', 'zh', 'uk'];

    /**
     * The languages new content is written in, and the ones the Website
     * Content language tabs offer. Arabic is deliberately absent: its
     * stored values are still served (SUPPORTED) and never touched, but
     * the site's content languages are these six.
     *
     * @var list<string>
     */
    private const CONTENT = ['en', 'fr', 'de', 'ru', 'zh', 'uk'];

    private const DEFAULT = 'en';

    /** @return list<string> */
    public static function all(): array
    {
        return self::SUPPORTED;
    }

    public static function default(): string
    {
        return self::DEFAULT;
    }

    public static function supports(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::SUPPORTED, strict: true);
    }

    /**
     * The languages content is authored in — the set the Website Content
     * language tabs render, and the one a seeder writes.
     *
     * @return list<string>
     */
    public static function content(): array
    {
        return self::CONTENT;
    }

    /**
     * Every locale key that may legitimately appear in stored content.
     *
     * @return list<string>
     */
    public static function stored(): array
    {
        return self::SUPPORTED;
    }

    /** Whether a key inside stored content names a locale rather than a content key. */
    public static function isStoredLocale(mixed $locale): bool
    {
        return is_string($locale) && in_array($locale, self::stored(), strict: true);
    }

    /**
     * The language's own name, for labelling a per-locale form field or tab.
     * An admin picking a language tab reads the language, not a code, and a
     * native name is unambiguous whichever locale the panel itself is in.
     */
    public static function nativeName(string $locale): string
    {
        return match ($locale) {
            'en' => 'English',
            'fr' => 'Français',
            'de' => 'Deutsch',
            'ru' => 'Русский',
            'zh' => '中文',
            'uk' => 'Українська',
            'ar' => 'العربية',
            default => strtoupper($locale),
        };
    }
}
