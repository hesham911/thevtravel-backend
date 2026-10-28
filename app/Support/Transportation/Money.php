<?php

namespace App\Support\Transportation;

use InvalidArgumentException;

/**
 * USD amounts as decimal strings, never as floats.
 *
 * Every figure in the financial module passes through here. A float cannot
 * hold 0.1 exactly, so adding a column of fares in floats drifts, and a
 * drifted balance is the difference between "this driver owes nothing" and
 * "this driver owes a cent" — which a settlement then refuses to close.
 * BCMath works on decimal strings and does not drift, so amounts arrive from
 * the database as decimal strings, stay strings through every sum and
 * comparison, and are only ever formatted for display.
 *
 * All amounts are USD. There is no conversion anywhere in this module, and
 * this class would be the wrong place to put one.
 *
 * BCMath truncates rather than rounds, so round() adds half a cent before
 * truncating — the same half-up convention AgeBandPricing uses, kept
 * identical on purpose so two parts of the application never disagree about
 * what 2.345 comes to.
 */
final class Money
{
    public const SCALE = 2;

    /** Working scale for intermediate products, before rounding back to cents. */
    private const WORKING_SCALE = 8;

    public const ZERO = '0.00';

    /**
     * The one currency the business books in, named here so a column that
     * records it has something to record rather than a literal scattered
     * through the application. It is not a setting: nothing converts, and
     * two amounts are always directly comparable.
     */
    public const CURRENCY = 'USD';

    /**
     * Reads whatever the database, a form or a factory hands over — decimal
     * string, int, float, null — as a two-decimal string. Null and blank
     * become null, so a missing amount is never silently 0.00; anything
     * non-numeric is a caller bug and says so.
     */
    public static function parse(int|float|string|null $amount): ?string
    {
        if ($amount === null || (is_string($amount) && trim($amount) === '')) {
            return null;
        }

        if (! is_numeric($amount)) {
            throw new InvalidArgumentException('A monetary amount must be numeric.');
        }

        // A float is printed at full precision first: casting it to a string
        // directly can lose digits depending on precision settings, and
        // sprintf gives BCMath something exact to work from.
        $value = is_float($amount) ? sprintf('%.'.self::WORKING_SCALE.'F', $amount) : (string) $amount;

        return self::round($value);
    }

    /** Like parse(), but a missing amount means zero — for summing a ledger. */
    public static function of(int|float|string|null $amount): string
    {
        return self::parse($amount) ?? self::ZERO;
    }

    public static function add(int|float|string|null ...$amounts): string
    {
        $total = self::ZERO;

        foreach ($amounts as $amount) {
            $total = bcadd($total, self::of($amount), self::SCALE);
        }

        return $total;
    }

    public static function subtract(int|float|string|null $from, int|float|string|null ...$amounts): string
    {
        $total = self::of($from);

        foreach ($amounts as $amount) {
            $total = bcsub($total, self::of($amount), self::SCALE);
        }

        return $total;
    }

    /**
     * A percentage of an amount, rounded half-up to cents — how a
     * commission is calculated from an agreed fare.
     */
    public static function percentageOf(int|float|string|null $amount, int|float|string|null $percentage): string
    {
        $product = bcmul(self::of($amount), self::of($percentage), self::WORKING_SCALE);

        return self::round(bcdiv($product, '100', self::WORKING_SCALE));
    }

    /** -1, 0 or 1, comparing at cent precision. */
    public static function compare(int|float|string|null $left, int|float|string|null $right): int
    {
        return bccomp(self::of($left), self::of($right), self::SCALE);
    }

    public static function isZero(int|float|string|null $amount): bool
    {
        return self::compare($amount, self::ZERO) === 0;
    }

    public static function isPositive(int|float|string|null $amount): bool
    {
        return self::compare($amount, self::ZERO) > 0;
    }

    public static function isNegative(int|float|string|null $amount): bool
    {
        return self::compare($amount, self::ZERO) < 0;
    }

    public static function greaterThan(int|float|string|null $left, int|float|string|null $right): bool
    {
        return self::compare($left, $right) > 0;
    }

    public static function min(int|float|string|null $left, int|float|string|null $right): string
    {
        return self::compare($left, $right) <= 0 ? self::of($left) : self::of($right);
    }

    /**
     * Clamps a balance at zero. Used where a balance is reported rather than
     * validated: an outstanding amount is never shown as negative, while the
     * net settlement figure keeps its sign because the sign is the answer.
     */
    public static function atLeastZero(int|float|string|null $amount): string
    {
        return self::isNegative($amount) ? self::ZERO : self::of($amount);
    }

    /** "1,234.50" — for a table cell or a statement line. */
    public static function format(int|float|string|null $amount): string
    {
        return number_format((float) self::of($amount), self::SCALE, '.', ',');
    }

    /** "$1,234.50". The module is USD-only, so the symbol is fixed. */
    public static function formatWithCurrency(int|float|string|null $amount): string
    {
        $value = self::of($amount);

        return self::isNegative($value)
            ? '-$'.self::format(bcmul($value, '-1', self::SCALE))
            : '$'.self::format($value);
    }

    /**
     * Half-up at two decimals on the decimal string itself. BCMath
     * truncates, so the half is added first — and subtracted first for a
     * negative value, so -2.345 rounds to -2.35 rather than -2.34.
     */
    private static function round(string $value): string
    {
        $half = '0.'.str_repeat('0', self::SCALE).'5';

        return bccomp($value, '0', self::WORKING_SCALE) < 0
            ? bcsub($value, $half, self::SCALE)
            : bcadd($value, $half, self::SCALE);
    }
}
