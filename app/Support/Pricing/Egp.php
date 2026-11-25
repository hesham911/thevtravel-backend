<?php

namespace App\Support\Pricing;

use App\Support\Transportation\Money;
use InvalidArgumentException;

/**
 * Egyptian pound amounts as decimal strings — the operation's cost currency.
 *
 * The application sells in USD and always has (see Money, which says so and
 * refuses to convert). It now PAYS in EGP: permits, lunches, vans and guides
 * are all settled locally. Those are two different jobs for two different
 * currencies, and keeping them in two classes is what stops an EGP figure
 * from being added to a USD one by accident — a mistake no amount of
 * decimal precision would catch.
 *
 * The one conversion in the application lives here, pointing one way only:
 * EGP cost in, USD selling price out. Nothing converts a customer-facing
 * figure back into pounds, because nothing needs to.
 *
 * Division is done at a wide scale and rounded exactly once, at the end. A
 * cost divided by a rate and rounded to cents before the markup is applied
 * drifts by a cent or two per booking, and those cents are the difference
 * between a margin report that reconciles and one that nearly does.
 */
final class Egp
{
    public const SCALE = 2;

    /** Working scale for conversions and intermediate products. */
    public const WORKING_SCALE = 8;

    /**
     * The exchange rate's own scale — four decimals, because 50.2375 is a
     * real rate and rounding it to cents would move every price derived from
     * it. Costs are money and round to two; a rate is a ratio and does not.
     */
    public const RATE_SCALE = 4;

    public const ZERO = '0.00';

    /** The cost currency's ISO code, recorded so a stored figure says what it is. */
    public const CURRENCY = 'EGP';

    /**
     * Reads what the database, a form or a factory hands over as a
     * two-decimal string. Null and blank stay null: a cost nobody has
     * configured is not a cost of zero, and the pricing service refuses to
     * quote rather than treating it as free.
     */
    public static function parse(int|float|string|null $amount): ?string
    {
        if ($amount === null || (is_string($amount) && trim($amount) === '')) {
            return null;
        }

        if (! is_numeric($amount)) {
            throw new InvalidArgumentException('An operating cost must be numeric.');
        }

        $value = is_float($amount) ? sprintf('%.'.self::WORKING_SCALE.'F', $amount) : (string) $amount;

        if (bccomp($value, '0', self::WORKING_SCALE) < 0) {
            throw new InvalidArgumentException('An operating cost cannot be negative.');
        }

        return self::round($value);
    }

    /**
     * An exchange rate as a four-decimal string, or null when there is none.
     *
     * Separate from parse() on purpose: parse() is for money and rounds to
     * cents, which would quietly turn a rate of 50.2375 into 50.24 and move
     * every price it produces. Zero and negative are left for the caller to
     * refuse — this only reads the number.
     */
    public static function parseRate(int|float|string|null $rate): ?string
    {
        if ($rate === null || (is_string($rate) && trim($rate) === '')) {
            return null;
        }

        if (! is_numeric($rate)) {
            throw new InvalidArgumentException('An exchange rate must be numeric.');
        }

        $value = is_float($rate) ? sprintf('%.'.self::WORKING_SCALE.'F', $rate) : (string) $rate;

        return bcadd($value, '0.'.str_repeat('0', self::RATE_SCALE).'5', self::RATE_SCALE);
    }

    /** Like parse(), but a missing cost means zero — for summing a total. */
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

    /** An amount multiplied by a traveller count. */
    public static function times(int|float|string|null $amount, int $quantity): string
    {
        if ($quantity < 0) {
            throw new InvalidArgumentException('A traveller count cannot be negative.');
        }

        return self::round(bcmul(self::of($amount), (string) $quantity, self::WORKING_SCALE));
    }

    /**
     * The one conversion in the application: an EGP cost as USD, at the rate
     * the caller supplies.
     *
     * The rate is never defaulted and never read from here. A caller without
     * a configured rate must refuse to quote — a plausible-looking price
     * built on a guessed rate is worse than no price, because nobody
     * notices it.
     *
     * Returned at the working scale, NOT rounded to cents: the markup is
     * applied to this figure and rounding twice is how a total ends up a
     * cent away from its own lines. Round once, at the end.
     */
    public static function toUsd(int|float|string|null $amount, string $egpPerUsd): string
    {
        if (bccomp($egpPerUsd, '0', self::WORKING_SCALE) <= 0) {
            throw new InvalidArgumentException('The EGP per USD rate must be greater than zero.');
        }

        return bcdiv(self::of($amount), $egpPerUsd, self::WORKING_SCALE);
    }

    /**
     * A percentage added to a cost, as a USD amount at the working scale —
     * cost × (1 + percentage ÷ 100).
     *
     * Markup on cost, not margin on revenue. 35% markup on 100 is 135, which
     * is a gross margin of about 26%. The two are routinely confused, so the
     * name says which one this is and the Filament preview shows both.
     */
    public static function applyMarkup(string $usdAtWorkingScale, int|float|string|null $percentage): string
    {
        $multiplier = bcadd('1', bcdiv(Money::of($percentage), '100', self::WORKING_SCALE), self::WORKING_SCALE);

        return bcmul($usdAtWorkingScale, $multiplier, self::WORKING_SCALE);
    }

    /**
     * Rounded UP to the next whole dollar — how the adult selling price is
     * set, by the approved policy.
     *
     * Up rather than nearest, deliberately: the figure is a cost divided by a
     * party size, and rounding it down would sell the party a fraction of a
     * dollar below what the day costs plus its markup. Done on the decimal
     * string, because BCMath truncates.
     */
    public static function ceilToWholeUnit(string $value): string
    {
        $truncated = bcadd($value, '0', 0);

        return bccomp($value, $truncated, self::WORKING_SCALE) > 0
            ? bcadd($truncated, '1', 0)
            : $truncated;
    }

    /** "9,000.00" — for a table cell or a cost preview. */
    public static function format(int|float|string|null $amount): string
    {
        return number_format((float) self::of($amount), self::SCALE, '.', ',');
    }

    /** "9,000.00 EGP". */
    public static function formatWithCurrency(int|float|string|null $amount): string
    {
        return self::format($amount).' '.self::CURRENCY;
    }

    /** Half-up at two decimals on the decimal string itself; BCMath truncates. */
    private static function round(string $value): string
    {
        return bcadd($value, '0.'.str_repeat('0', self::SCALE).'5', self::SCALE);
    }
}
