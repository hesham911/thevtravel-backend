<?php

namespace App\Support\Journeys;

use App\Models\JourneyDeparture;
use Illuminate\Support\Str;

/**
 * The reference an operations team calls a departure by — on a manifest, on
 * the phone to a driver, in a note to a guide.
 *
 * The same shape and the same reasoning as the booking reference: random
 * rather than sequential so it cannot be counted, and drawn from an alphabet
 * without I, O, 0 or 1 so a reference read aloud over a bad line cannot come
 * back as a different one. Only the prefix differs, which is what tells an
 * administrator which kind of record they are holding.
 *
 * Uniqueness is owned by the unique index on the column; the check here only
 * avoids the common collision, and the caller still handles the database's
 * refusal.
 */
class JourneyDepartureReference
{
    private const PREFIX = 'DEP';

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const LENGTH = 8;

    private const ATTEMPTS = 5;

    public static function generate(): string
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $candidate = self::candidate();

            if (! JourneyDeparture::query()->where('reference', $candidate)->exists()) {
                return $candidate;
            }
        }

        return self::candidate();
    }

    private static function candidate(): string
    {
        $body = '';

        for ($index = 0; $index < self::LENGTH; $index++) {
            $body .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return self::PREFIX.'-'.$body;
    }

    public static function matches(string $value): bool
    {
        return (bool) preg_match(
            '/^'.self::PREFIX.'-['.self::ALPHABET.']{'.self::LENGTH.'}$/',
            Str::upper($value),
        );
    }
}
