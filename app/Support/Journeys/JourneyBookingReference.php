<?php

namespace App\Support\Journeys;

use App\Models\JourneyBooking;
use Illuminate\Support\Str;

/**
 * The public reference a journey customer is given and quotes back on
 * WhatsApp.
 *
 * The same shape and the same reasoning as the transportation reference —
 * random rather than sequential, so it cannot be counted or guessed, and
 * drawn from an alphabet without I, O, 0 or 1 so a reference read aloud or
 * copied off a screen cannot come back as a different one. Only the prefix
 * differs, which is what tells an administrator at a glance which kind of
 * booking they are looking at.
 *
 * Uniqueness is owned by the unique index on the column; the check here only
 * avoids the common collision, and the caller still handles the database's
 * refusal.
 */
class JourneyBookingReference
{
    private const PREFIX = 'JNY';

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const LENGTH = 8;

    private const ATTEMPTS = 5;

    public static function generate(): string
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $candidate = self::candidate();

            if (! JourneyBooking::withTrashed()->where('reference', $candidate)->exists()) {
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

    /** Whether a string looks like a reference this class could have produced. */
    public static function matches(string $value): bool
    {
        return (bool) preg_match(
            '/^'.self::PREFIX.'-['.self::ALPHABET.']{'.self::LENGTH.'}$/',
            Str::upper($value),
        );
    }
}
