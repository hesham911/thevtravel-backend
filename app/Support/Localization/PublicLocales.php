<?php

namespace App\Support\Localization;

/**
 * The locales the public site is served in, and the one used when a request
 * asks for none.
 *
 * Single source of truth for anything that has to enumerate public locales
 * rather than merely react to the active one — request locale negotiation
 * (SetPublicLocale) and the SEO layer's hreflang alternates both read it, so
 * a page can never advertise an alternate for a language the API does not
 * serve. Generic core: it describes the application's language surface, not
 * any particular page or product.
 */
class PublicLocales
{
    /** @var list<string> Ordered — callers that serialize locales stay deterministic. */
    private const SUPPORTED = ['ar', 'en'];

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
}
