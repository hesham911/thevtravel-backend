<?php

namespace Tests\Unit\Support\Pricing;

use App\Support\Pricing\Egp;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The cost currency's arithmetic: decimal strings, one conversion, and a
 * round-up that only ever goes one way.
 *
 * Unit tests rather than feature tests because none of this touches the
 * database. The cases that matter are the ones where a float would have
 * given a different answer.
 */
class EgpTest extends TestCase
{
    public function test_a_missing_cost_is_null_rather_than_zero(): void
    {
        // The distinction the whole model rests on: a cost nobody has
        // configured is not a cost of nothing.
        $this->assertNull(Egp::parse(null));
        $this->assertNull(Egp::parse(''));
        $this->assertNull(Egp::parse('   '));
        $this->assertSame('0.00', Egp::parse('0'));
        $this->assertSame('0.00', Egp::of(null));
    }

    public function test_a_non_numeric_or_negative_cost_is_a_caller_bug(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Egp::parse('abc');
    }

    public function test_a_negative_cost_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Egp::parse('-1');
    }

    public function test_costs_add_and_multiply_as_decimal_strings(): void
    {
        $this->assertSame('12000.00', Egp::add('9000.00', '3000.00'));
        $this->assertSame('24000.00', Egp::times('3000.00', 8));
        $this->assertSame('0.00', Egp::times('3000.00', 0));
    }

    public function test_a_traveller_count_cannot_be_negative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Egp::times('100.00', -1);
    }

    public function test_the_conversion_is_done_at_a_wide_scale_and_not_rounded_early(): void
    {
        // 36 000 ÷ 50 is exact; the point is the scale it comes back at, so
        // the markup is applied before anything is rounded to cents.
        $this->assertSame('720.00000000', Egp::toUsd('36000.00', '50'));

        // 33 000 ÷ 48 = 687.50 exactly, at eight decimals.
        $this->assertSame('687.50000000', Egp::toUsd('33000.00', '48'));
    }

    public function test_a_zero_or_negative_rate_is_refused_rather_than_dividing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Egp::toUsd('1000.00', '0');
    }

    public function test_markup_is_added_to_cost_not_taken_as_a_margin_on_revenue(): void
    {
        // 35% markup on 240 is 324, which is a gross margin of ~25.9%. The
        // two numbers are routinely confused; this is the one the model uses.
        $this->assertSame('324.00000000', Egp::applyMarkup('240.00000000', '35'));
        $this->assertSame('600.00000000', Egp::applyMarkup('480.00000000', '25'));
        // Zero markup means selling at cost, not a refusal.
        $this->assertSame('480.00000000', Egp::applyMarkup('480.00000000', '0'));
    }

    public function test_the_adult_price_rounds_up_to_the_whole_dollar(): void
    {
        // Up, not to nearest: 122.22 becomes 123, where rounding would have
        // given 122 and sold the party below cost plus markup.
        $this->assertSame('123', Egp::ceilToWholeUnit('122.22222222'));
        $this->assertSame('113', Egp::ceilToWholeUnit('112.50000000'));
        $this->assertSame('118', Egp::ceilToWholeUnit('117.85714285'));
        // An exact figure is left alone rather than pushed up a dollar.
        $this->assertSame('162', Egp::ceilToWholeUnit('162.00000000'));
        $this->assertSame('0', Egp::ceilToWholeUnit('0.00000000'));
    }

    public function test_the_exchange_rate_keeps_four_decimals(): void
    {
        // Rounding a rate to cents would move every price derived from it.
        $this->assertSame('50.2375', Egp::parseRate('50.2375'));
        $this->assertSame('50.0000', Egp::parseRate('50'));
        $this->assertNull(Egp::parseRate(null));
        $this->assertNull(Egp::parseRate(''));
    }

    public function test_amounts_format_with_their_currency_named(): void
    {
        $this->assertSame('9,000.00', Egp::format('9000.00'));
        $this->assertSame('9,000.00 EGP', Egp::formatWithCurrency('9000.00'));
        // A missing cost formats as zero only where a caller asked for a
        // formatted total; the null case is the caller's to handle.
        $this->assertSame('0.00 EGP', Egp::formatWithCurrency(null));
    }
}
