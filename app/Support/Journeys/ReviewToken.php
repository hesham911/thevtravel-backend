<?php

namespace App\Support\Journeys;

use App\Models\JourneyBooking;
use Illuminate\Support\Str;

/**
 * The secret behind a booking's review link and QR code.
 *
 * This is the only thing standing between a stranger and a customer's
 * booking photographs, so it is nothing like a reference: it is long,
 * generated from a cryptographically secure source, and deliberately
 * unreadable. The booking's own id and its human reference never appear in
 * the link — a sequential identifier as the security mechanism would let
 * anyone walk the whole table.
 *
 * 32 random bytes rendered as 64 hexadecimal characters, matching the
 * column. Tokens are compared in full by an indexed lookup and are never
 * logged or served back to the public API.
 */
class ReviewToken
{
    private const BYTES = 32;

    private const ATTEMPTS = 5;

    public static function generate(): string
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $candidate = bin2hex(random_bytes(self::BYTES));

            if (! JourneyBooking::withTrashed()->where('review_token', $candidate)->exists()) {
                return $candidate;
            }
        }

        return bin2hex(random_bytes(self::BYTES));
    }

    /**
     * Whether a string is even shaped like a token. Checked before the
     * database is asked, so a malformed URL costs a regex rather than a
     * query, and so nothing unexpected reaches the lookup.
     */
    public static function matches(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{'.(self::BYTES * 2).'}$/', Str::lower($value));
    }
}
