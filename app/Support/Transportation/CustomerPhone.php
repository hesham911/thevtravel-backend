<?php

namespace App\Support\Transportation;

use Propaganistas\LaravelPhone\PhoneNumber as PhoneParser;
use Throwable;

/**
 * A guest's phone number as the three forms the module needs: the calling
 * code and national number they typed, and the single E.164 string
 * everything else works from.
 *
 * The guest picks a calling code rather than a country, so there is no
 * region to parse against — the two parts are joined and parsed as an
 * international number. libphonenumber is asked first because it is the only
 * thing that can tell "+20 10 1234 5678" and "+201012345678" are the same
 * number; when it cannot make sense of the input at all, the digits are
 * joined as given rather than discarding a number the dispatcher can still
 * dial. Validity is the request's job (see TransportationBookingRequest) —
 * this class only normalizes.
 */
class CustomerPhone
{
    private function __construct(
        public readonly string $countryCode,
        public readonly string $nationalNumber,
        public readonly string $e164,
    ) {}

    public static function make(string $countryCode, string $nationalNumber): self
    {
        $countryCode = '+'.self::digits($countryCode);
        $nationalNumber = self::digits($nationalNumber);

        return new self($countryCode, $nationalNumber, self::normalize($countryCode.$nationalNumber));
    }

    private static function normalize(string $international): string
    {
        try {
            return (new PhoneParser($international))->formatE164();
        } catch (Throwable) {
            return $international;
        }
    }

    private static function digits(string $value): string
    {
        return (string) preg_replace('/\D/', '', $value);
    }
}
