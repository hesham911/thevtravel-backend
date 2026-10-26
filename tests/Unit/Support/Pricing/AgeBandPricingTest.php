<?php

namespace Tests\Unit\Support\Pricing;

use App\Enums\AgeBand;
use App\Support\Pricing\AgeBandPricing;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The age-band policy: under 5 free, 5–12 half price, over 12 full price.
 *
 * The boundaries and the rounding are the whole point of the class — the
 * booking module will price travellers with it — so both are pinned here
 * rather than inferred from a journey's payload.
 */
class AgeBandPricingTest extends TestCase
{
    public static function ageBands(): array
    {
        return [
            'newborn' => [0, AgeBand::Infant],
            'last free age' => [4, AgeBand::Infant],
            'first child age' => [5, AgeBand::Child],
            'last child age' => [12, AgeBand::Child],
            'first adult age' => [13, AgeBand::Adult],
            'grown adult' => [40, AgeBand::Adult],
        ];
    }

    #[DataProvider('ageBands')]
    public function test_each_age_falls_in_exactly_one_band(int $age, AgeBand $expected): void
    {
        $this->assertSame($expected, AgeBandPricing::bandForAge($age));
    }

    public function test_the_bands_price_an_adult_fare_at_nothing_half_and_full(): void
    {
        $this->assertSame('0.00', AgeBandPricing::priceForAge('3200.00', 4));
        $this->assertSame('1600.00', AgeBandPricing::priceForAge('3200.00', 5));
        $this->assertSame('1600.00', AgeBandPricing::priceForAge('3200.00', 12));
        $this->assertSame('3200.00', AgeBandPricing::priceForAge('3200.00', 13));
    }

    /**
     * Half of an odd number of cents lands on a half-cent. It is rounded
     * half-up on the decimal string rather than through a float, so the
     * result is exact and never 1599.9999999999998.
     */
    public function test_a_half_price_that_lands_on_a_half_cent_rounds_up(): void
    {
        $this->assertSame('1600.00', AgeBandPricing::priceForAge('3199.99', 7));
        $this->assertSame('787.51', AgeBandPricing::priceForAge('1575.01', 7));
        $this->assertSame('0.01', AgeBandPricing::priceForAge('0.01', 7));
        $this->assertSame('0.50', AgeBandPricing::priceForAge('0.99', 7));
    }

    public function test_a_journey_with_no_price_prices_no_band(): void
    {
        $this->assertNull(AgeBandPricing::priceForAge(null, 30));
        $this->assertNull(AgeBandPricing::priceForBand('', AgeBand::Adult));

        foreach (AgeBandPricing::pricedBands(null) as $band) {
            $this->assertNull($band['price']);
        }
    }

    public function test_the_priced_policy_carries_every_band_in_order(): void
    {
        $bands = AgeBandPricing::pricedBands('100');

        $this->assertSame(
            [['infant', 0, 4, '0.00'], ['child', 5, 12, '50.00'], ['adult', 13, null, '100.00']],
            array_map(fn (array $b): array => [$b['band'], $b['min_age'], $b['max_age'], $b['price']], $bands),
        );
    }

    public function test_a_negative_age_or_price_is_a_caller_error_not_a_free_ticket(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AgeBandPricing::bandForAge(-1);
    }

    public function test_a_negative_price_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AgeBandPricing::priceForBand('-10.00', AgeBand::Adult);
    }

    public function test_a_non_numeric_price_is_rejected_rather_than_silently_zero(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AgeBandPricing::priceForBand('free', AgeBand::Adult);
    }
}
