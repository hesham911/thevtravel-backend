<?php

namespace App\Support\Transportation;

use App\Models\TransportationBooking;
use Illuminate\Support\Str;

/**
 * The public reference a guest is given and quotes back on the phone.
 *
 * Random rather than sequential on purpose: the reference is the only
 * identifier that leaves the system, and a counter would tell anyone who
 * received one how many bookings exist and let them guess their neighbours.
 *
 * The characters are drawn from an alphabet with I, O, 0 and 1 removed, so a
 * reference read out loud or copied off a screen cannot come back as a
 * different one. Uniqueness is owned by the unique index on the column; the
 * check here only avoids the common collision, and the caller still handles
 * the database's refusal (see CreateGuestTransportationBooking).
 */
class BookingReference
{
    private const PREFIX = 'TRF';

    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const LENGTH = 8;

    private const ATTEMPTS = 5;

    public static function generate(): string
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $candidate = self::candidate();

            if (! TransportationBooking::withTrashed()->where('reference', $candidate)->exists()) {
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
