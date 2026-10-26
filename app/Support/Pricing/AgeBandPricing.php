<?php

namespace App\Support\Pricing;

use App\Enums\AgeBand;
use InvalidArgumentException;

/**
 * The age-band pricing policy, in one place.
 *
 * A journey stores one number: the base adult price. What a traveller of a
 * given age pays is derived from it here and nowhere else, so the booking
 * module that comes later reuses this class rather than restating the
 * bands — and a change to the policy is a change to this file alone.
 *
 * The bands are non-overlapping and cover every age:
 *
 *   under 5      free          ×0
 *   5 to 12      half price    ×0.5
 *   over 12      full price    ×1
 *
 * Money is handled as a decimal string throughout — never a float. Prices
 * come out of the database as a decimal string, are multiplied with BCMath
 * and are rounded half-up to two decimals, so a half-price 3 199.99 is
 * 1 600.00 rather than 1 599.995 or a binary-float approximation of it.
 * Currency is the journey's own: nothing here converts between currencies.
 */
final class AgeBandPricing
{
    public const SCALE = 2;

    /**
     * Each band's inclusive age bounds and its share of the adult price.
     * `max_age` null means the band has no upper bound.
     *
     * @var array<string, array{min_age: int, max_age: int|null, multiplier: string}>
     */
    private const BANDS = [
        AgeBand::Infant->value => ['min_age' => 0, 'max_age' => 4, 'multiplier' => '0'],
        AgeBand::Child->value => ['min_age' => 5, 'max_age' => 12, 'multiplier' => '0.5'],
        AgeBand::Adult->value => ['min_age' => 13, 'max_age' => null, 'multiplier' => '1'],
    ];

    /**
     * The policy as data, in band order, for a public payload or a form.
     *
     * @return list<array{band: AgeBand, min_age: int, max_age: int|null, multiplier: string}>
     */
    public static function bands(): array
    {
        $bands = [];

        foreach (self::BANDS as $value => $band) {
            $bands[] = [
                'band' => AgeBand::from($value),
                'min_age' => $band['min_age'],
                'max_age' => $band['max_age'],
                'multiplier' => $band['multiplier'],
            ];
        }

        return $bands;
    }

    public static function multiplierFor(AgeBand $band): string
    {
        return self::BANDS[$band->value]['multiplier'];
    }

    /**
     * The band a traveller of this age falls in. The bands are contiguous,
     * so every non-negative age resolves; a negative one is a caller bug
     * rather than a traveller.
     */
    public static function bandForAge(int $age): AgeBand
    {
        if ($age < 0) {
            throw new InvalidArgumentException("Age cannot be negative, got {$age}.");
        }

        foreach (self::BANDS as $value => $band) {
            if ($age >= $band['min_age'] && ($band['max_age'] === null || $age <= $band['max_age'])) {
                return AgeBand::from($value);
            }
        }

        // Unreachable while the adult band stays open-ended; kept so a future
        // edit that leaves a gap fails loudly instead of silently charging 0.
        throw new InvalidArgumentException("No age band covers age {$age}.");
    }

    /**
     * What a traveller in this band pays for an adult price, as a decimal
     * string with two decimals. A journey with no price yet yields null —
     * the site shows "Price on request" rather than a fabricated 0.00.
     */
    public static function priceForBand(int|float|string|null $adultPrice, AgeBand $band): ?string
    {
        $base = self::normalize($adultPrice);

        if ($base === null) {
            return null;
        }

        return self::round(bcmul($base, self::multiplierFor($band), self::SCALE + 4));
    }

    /** What a traveller of this age pays, as a decimal string with two decimals. */
    public static function priceForAge(int|float|string|null $adultPrice, int $age): ?string
    {
        return self::priceForBand($adultPrice, self::bandForAge($age));
    }

    /**
     * The whole policy priced for one journey, ready to serialize beside it.
     *
     * @return list<array{band: string, min_age: int, max_age: int|null, multiplier: string, price: ?string}>
     */
    public static function pricedBands(int|float|string|null $adultPrice): array
    {
        return array_map(
            fn (array $band): array => [
                'band' => $band['band']->value,
                'min_age' => $band['min_age'],
                'max_age' => $band['max_age'],
                'multiplier' => $band['multiplier'],
                'price' => self::priceForBand($adultPrice, $band['band']),
            ],
            self::bands(),
        );
    }

    /** A stored price as a two-decimal string, or null when there is none. */
    public static function format(int|float|string|null $amount): ?string
    {
        $normalized = self::normalize($amount);

        return $normalized === null ? null : self::round($normalized);
    }

    /**
     * Accepts what the database and a form actually hand over — a decimal
     * string, an int, a float — and rejects anything that is not a
     * non-negative number, so a stray "" or "abc" can never become 0.00.
     */
    private static function normalize(int|float|string|null $amount): ?string
    {
        if ($amount === null || (is_string($amount) && trim($amount) === '')) {
            return null;
        }

        if (! is_numeric($amount)) {
            throw new InvalidArgumentException('A price must be numeric.');
        }

        $value = is_float($amount) ? sprintf('%.8F', $amount) : (string) $amount;

        if (bccomp($value, '0', self::SCALE + 4) < 0) {
            throw new InvalidArgumentException('A price cannot be negative.');
        }

        return $value;
    }

    /**
     * Half-up at two decimals, done on the decimal string rather than on a
     * float: BCMath truncates, so the half is added before truncating.
     */
    private static function round(string $value): string
    {
        return bcadd($value, '0.'.str_repeat('0', self::SCALE).'5', self::SCALE);
    }
}
