<?php

namespace App\Content;

/**
 * Reads the seed copy for one page out of database/data/pages.
 *
 * The copy lives in a data file rather than inline in
 * WebsiteContentDefinitions because two things need the same words: the
 * definition, as the `default_data` a section's row is created with, and the
 * page's seeder, for the child rows (cards, steps, questions) that are
 * records rather than fields. One file, read once per request, keeps them
 * from drifting apart — the same reason the journey catalogue's import reads
 * database/data/journeys.php.
 *
 * Every leaf is a {en, fr, de, ru, zh, uk} map — one entry per language in
 * PublicLocales::content(), so a fresh install has professional default copy
 * in every language the site is served in rather than English standing in for
 * the ones nobody has written yet.
 *
 * Three kinds of leaf deliberately carry English only, and the API's own
 * fallback serves that one value to every language:
 *
 *  - The brand name itself (the header's `logo_alt`).
 *  - Literal addresses (the Contact cards' `hello@`/`support@` labels).
 *  - `public_path`, the shared page path. Locale prefixes are derived at
 *    runtime, so no per-language path values need to be seeded.
 */
final class PageContentData
{
    /** @var array<string, array<string, mixed>> */
    private static array $loaded = [];

    /**
     * @param  string  $page  The data file's name, e.g. 'about' or 'shared'.
     * @return array<string, mixed>
     */
    public static function page(string $page): array
    {
        return self::$loaded[$page] ??= require database_path("data/pages/{$page}.php");
    }

    /**
     * One section's default `data` payload.
     *
     * @return array<string, mixed>
     */
    public static function section(string $page, string $sectionKey): array
    {
        return self::page($page)['sections'][$sectionKey] ?? [];
    }

    /**
     * One section's child rows, in display order.
     *
     * @return list<array<string, mixed>>
     */
    public static function items(string $page, string $sectionKey): array
    {
        return self::page($page)['items'][$sectionKey] ?? [];
    }
}
