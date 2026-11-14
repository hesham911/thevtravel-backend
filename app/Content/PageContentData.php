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
 * Every leaf is a {en, fr, de, ru, zh} map, transcribed from the implemented
 * frontend in the five languages it was written in. Ukrainian is deliberately
 * absent: it is authored in the admin panel's language tabs rather than seeded
 * here, and falls back to English until an editor writes it.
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
