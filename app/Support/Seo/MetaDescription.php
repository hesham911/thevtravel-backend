<?php

namespace App\Support\Seo;

use Illuminate\Support\Str;

/**
 * Deterministic meta-description fallback derived from an existing body
 * field: tags stripped, whitespace collapsed, cut to a search-snippet-sized
 * length. Used wherever a record has no admin-entered meta_description so
 * the public API still answers with something safe rather than null.
 */
final class MetaDescription
{
    public const MAX_LENGTH = 160;

    public static function fromText(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text))));

        return $plain === '' ? null : Str::limit($plain, self::MAX_LENGTH, '…');
    }
}
