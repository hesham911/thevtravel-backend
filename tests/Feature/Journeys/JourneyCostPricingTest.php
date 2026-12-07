<?php

namespace Tests\Feature\Journeys;

use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Services\Journeys\JourneyCostPricing;
use Database\Factories\JourneyFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The cost-based model: what a day costs to run, and the adult price that
 * covers it.
 *
 * The whole table is asserted explicitly rather than computed in the test,
 * because a test that reruns the production formula proves only that the
 * formula equals itself. These are the figures the business signed off, at
 * the worked Luxor costs and 50 EGP per USD:
 *
 *   Private   1 → $324    2 → $203    3 → $162
 *   Group     4 → $150    5 → $135    6 → $125    7 → $118    8 → $113
 *   Minibus   9 → $123   10 → $118   16 → $102
 */
class JourneyCostPricingTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    private function pricing(): JourneyCostPricing
    {
        return app(JourneyCostPricing::class);
    }

    // ── The price table ──────────────────────────────────────────────────

    public function test_private_bookings_of_one_to_three_travellers(): void
    {
        $journey = $this->publishedJourney();

        $expected = [
            1 => ['12000.00', '240.00', '324.00'],
            2 => ['15000.00', '300.00', '203.00'],
            3 => ['18000.00', '360.00', '162.00'],
        ];

        foreach ($expected as $travellers => [$costEgp, $costUsd, $adultPrice]) {
            $price = $this->pricing()->price($journey, JourneyBookingType::Private, $travellers);

            $this->assertSame($costEgp, $price->totalCostEgp, "cost EGP for {$travellers}");
            $this->assertSame($costUsd, $price->totalCostUsd, "cost USD for {$travellers}");
            $this->assertSame($adultPrice, $price->adultPriceUsd, "adult price for {$travellers}");
            // Every private booking is an exclusive car, whatever its size.
            $this->assertSame(VehicleCategory::PrivateCar, $price->vehicle);
            $this->assertSame('35.00', $price->markupPercentage);
        }
    }

    public function test_group_bookings_of_four_to_eight_travellers_use_the_microbus(): void
    {
        $journey = $this->publishedJourney();

        $expected = [
            4 => ['24000.00', '480.00', '150.00'],
            5 => ['27000.00', '540.00', '135.00'],
            6 => ['30000.00', '600.00', '125.00'],
            7 => ['33000.00', '660.00', '118.00'],
            8 => ['36000.00', '720.00', '113.00'],
        ];

        foreach ($expected as $travellers => [$costEgp, $costUsd, $adultPrice]) {
            $price = $this->pricing()->price($journey, JourneyBookingType::Group, $travellers);

            $this->assertSame($costEgp, $price->totalCostEgp, "cost EGP for {$travellers}");
            $this->assertSame($costUsd, $price->totalCostUsd, "cost USD for {$travellers}");
            $this->assertSame($adultPrice, $price->adultPriceUsd, "adult price for {$travellers}");
            $this->assertSame(VehicleCategory::Microbus, $price->vehicle);
            $this->assertSame('25.00', $price->markupPercentage);
        }
    }

    public function test_group_bookings_of_nine_to_sixteen_travellers_use_the_minibus(): void
    {
        $journey = $this->journeyWithMinibus('14000.00');

        $expected = [
            9 => ['44000.00', '880.00', '123.00'],
            10 => ['47000.00', '940.00', '118.00'],
            16 => ['65000.00', '1300.00', '102.00'],
        ];

        foreach ($expected as $travellers => [$costEgp, $costUsd, $adultPrice]) {
            $price = $this->pricing()->price($journey, JourneyBookingType::Group, $travellers);

            $this->assertSame($costEgp, $price->totalCostEgp, "cost EGP for {$travellers}");
            $this->assertSame($costUsd, $price->totalCostUsd, "cost USD for {$travellers}");
            $this->assertSame($adultPrice, $price->adultPriceUsd, "adult price for {$travellers}");
            $this->assertSame(VehicleCategory::Minibus, $price->vehicle);
        }
    }

    /**
     * The vehicle switches on the combined head count, at exactly eight and
     * nine. An off-by-one here puts nine people in an eight-seat van.
     */
    public function test_the_vehicle_tier_changes_between_eight_and_nine(): void
    {
        $journey = $this->journeyWithMinibus();

        $this->assertSame(
            VehicleCategory::Microbus,
            $this->pricing()->price($journey, JourneyBookingType::Group, 8)->vehicle,
        );
        $this->assertSame(
            VehicleCategory::Minibus,
            $this->pricing()->price($journey, JourneyBookingType::Group, 9)->vehicle,
        );
    }

    // ── The formula's parts, one at a time ───────────────────────────────

    public function test_the_fixed_and_variable_halves_of_the_cost_are_reported_separately(): void
    {
        $price = $this->pricing()->price($this->publishedJourney(), JourneyBookingType::Group, 6);

        // Vehicle and guide, bought once for the van.
        $this->assertSame('12000.00', $price->fixedCostEgp);
        // Permits and lunches, bought per head.
        $this->assertSame('18000.00', $price->variableCostEgp);
        $this->assertSame('30000.00', $price->totalCostEgp);
    }

    public static function ceilingPrices(): array
    {
        return [
            'one cent above' => ['93.01', '94.00'],
            'half dollar' => ['93.50', '94.00'],
            'group half dollar' => ['112.50', '113.00'],
            'private half dollar' => ['202.50', '203.00'],
            'exact whole dollar' => ['108.00', '108.00'],
            'below half cent' => ['108.0002', '109.00'],
        ];
    }

    #[DataProvider('ceilingPrices')]
    public function test_ceiling_applies_to_the_precise_unit_before_cent_rounding(string $unrounded, string $expected): void
    {
        $journey = $this->publishedJourney();
        $journey->forceFill([
            'private_vehicle_cost_egp' => '0.00',
            'operating_cost_items' => [JourneyFactory::expense('item_permits', 'Permits', bcmul($unrounded, '50', 2), 'per_traveler')],
            'passenger_markups' => [2 => '0.00'],
        ])->save();
        $journey = $journey->fresh();

        $price = $this->pricing()->price($journey, JourneyBookingType::Private, 2);

        $this->assertSame($expected, $price->adultPriceUsd);
    }

    public function test_the_unit_price_rounds_up_to_whole_dollars_and_totals_use_rounded_units(): void
    {
        $journey = $this->journeyWithMinibus('14000.00');

        // Round the unit up to whole dollars before multiplying by the party count.
        $price = $this->pricing()->price($journey, JourneyBookingType::Group, 9);

        $this->assertSame('1107.00', $price->baseSellingTotalUsd);
        $this->assertSame('123.00', $price->adultPriceUsd);
        // The public unit multiplied by nine reconciles to the charged total.
        $this->assertSame('1107.00', $price->allAdultRevenueUsd());
    }

    public function test_changing_the_exchange_rate_changes_the_dollar_price_and_not_the_pound_cost(): void
    {
        $journey = $this->publishedJourney();

        $atFifty = $this->pricing()->price($journey, JourneyBookingType::Group, 4);

        $this->configureExchangeRate('40.0000');
        $atForty = $this->pricing()->price($journey, JourneyBookingType::Group, 4);

        // The cost in pounds is a fact about the suppliers and does not move.
        $this->assertSame('24000.00', $atFifty->totalCostEgp);
        $this->assertSame('24000.00', $atForty->totalCostEgp);

        // The dollar figures do: 24 000 ÷ 40 = 600, x 1.25 = 750, ÷ 4 = 188.
        $this->assertSame('150.00', $atFifty->adultPriceUsd);
        $this->assertSame('188.00', $atForty->adultPriceUsd);
        $this->assertSame('50.0000', $atFifty->egpPerUsd);
        $this->assertSame('40.0000', $atForty->egpPerUsd);
    }

    public function test_a_four_decimal_exchange_rate_is_used_at_its_full_precision(): void
    {
        $journey = $this->publishedJourney();
        $this->configureExchangeRate('50.2375');

        $price = $this->pricing()->price($journey, JourneyBookingType::Group, 4);

        // 24 000 ÷ 50.2375 = 477.7308…, x 1.25 = 597.16…, ÷ 4 = 149.29 → 150.
        $this->assertSame('50.2375', $price->egpPerUsd);
        $this->assertSame('477.73', $price->totalCostUsd);
        $this->assertSame('150.00', $price->adultPriceUsd);
    }

    public function test_each_cost_input_moves_the_price_on_its_own(): void
    {
        $journey = $this->publishedJourney();
        $baseline = $this->pricing()->price($journey, JourneyBookingType::Group, 4)->adultPriceUsd;
        $this->assertSame('150.00', $baseline);

        // A per-head cost multiplies by the party: +500 EGP of permits on
        // four heads is +2 000 EGP, which is +40 USD on the total and +12.50
        // per adult, rounded up to 163.
        $journey = $this->setExpense($journey, self::EXPENSE_PERMITS, '3000.00');
        $this->assertSame('163.00', $this->pricing()->price($journey, JourneyBookingType::Group, 4)->adultPriceUsd);

        // A per-departure cost does not: +3 000 EGP of guide is +60 USD on
        // the total whatever the party size.
        $journey = $this->setExpense($journey, self::EXPENSE_PERMITS, '2500.00');
        $journey = $this->setExpense($journey, self::EXPENSE_GUIDE, '6000.00');
        $this->assertSame('169.00', $this->pricing()->price($journey, JourneyBookingType::Group, 4)->adultPriceUsd);

        // And the vehicle cost only through the tier that applies.
        $journey = $this->setExpense($journey, self::EXPENSE_GUIDE, '3000.00');
        $journey->forceFill(['microbus_cost_egp' => '13000.00'])->save();
        $this->assertSame('175.00', $this->pricing()->price($journey->fresh(), JourneyBookingType::Group, 4)->adultPriceUsd);
    }

    public function test_the_markup_is_per_exact_passenger_count(): void
    {
        $journey = $this->publishedJourney();
        $journey->forceFill([
            'passenger_markups' => [3 => '50.00', 4 => '10.00'],
        ])->save();

        // 18 000 ÷ 50 = 360, x 1.50 = 540, ÷ 3 = 180.
        $this->assertSame('180.00', $this->pricing()->price($journey->fresh(), JourneyBookingType::Private, 3)->adultPriceUsd);
        // 24 000 ÷ 50 = 480, x 1.10 = 528, ÷ 4 = 132.
        $this->assertSame('132.00', $this->pricing()->price($journey->fresh(), JourneyBookingType::Group, 4)->adultPriceUsd);
    }

    public function test_the_markup_and_the_gross_margin_are_reported_as_different_numbers(): void
    {
        $price = $this->pricing()->price($this->publishedJourney(), JourneyBookingType::Private, 3);

        // A 35% markup on cost is a gross margin of about 25.93% on revenue.
        // The admin preview shows both so nobody reads one as the other.
        $this->assertSame('35.00', $price->markupPercentage);
        $this->assertSame('25.93', $price->grossMarginPercentage());
        $this->assertSame('126.00', $price->allAdultProfitUsd());
    }

    // ── Refusals ─────────────────────────────────────────────────────────

    public function test_a_party_that_does_not_suit_the_chosen_type_is_refused(): void
    {
        $journey = $this->publishedJourney();

        $refused = 0;

        foreach ([[JourneyBookingType::Private, 4], [JourneyBookingType::Private, 0], [JourneyBookingType::Group, 3], [JourneyBookingType::Group, 17]] as [$type, $travellers]) {
            try {
                $this->pricing()->price($journey, $type, $travellers);
                $this->fail("A {$type->value} booking of {$travellers} was priced.");
            } catch (JourneyBookingException) {
                // Expected: refused, never reclassified.
                $refused++;
            }
        }

        $this->assertSame(4, $refused);
    }

    public function test_a_missing_vehicle_cost_refuses_that_party_size_only(): void
    {
        // The real state of the operation: no minibus has been priced.
        $journey = $this->publishedJourney();

        // Eight travellers are fine — the microbus is priced.
        $this->assertSame('113.00', $this->pricing()->price($journey, JourneyBookingType::Group, 8)->adultPriceUsd);

        // Nine are not, and the refusal names the field to fill in.
        try {
            $this->pricing()->price($journey, JourneyBookingType::Group, 9);
            $this->fail('A nine-traveller booking was priced with no minibus cost.');
        } catch (JourneyBookingException $exception) {
            $this->assertStringContainsString(
                __('admin.journey_pricing.field_minibus_cost_egp'),
                $exception->getMessage(),
            );
        }

        $this->assertSame(
            ['minibus_cost_egp'],
            $this->pricing()->missingInputsFor($journey, JourneyBookingType::Group, 9),
        );
        $this->assertFalse($this->pricing()->canPrice($journey, JourneyBookingType::Group, 9));
    }

    public function test_every_missing_input_is_named_in_one_refusal(): void
    {
        $journey = $this->unconfiguredJourney();

        $missing = $this->pricing()->missingInputsFor($journey, JourneyBookingType::Private, 2);

        // All of them, not just the first: an administrator setting a journey
        // up should be told the whole list in one go.
        // The vehicle and the markup: the only two configuration values that
        // are columns. Everything else a journey costs is a row the owner
        // adds, and a journey with no rows has no unmet expense to name.
        $this->assertEqualsCanonicalizing([
            'private_vehicle_cost_egp',
            'passenger_markups.2',
        ], $missing);
    }

    public function test_no_exchange_rate_refuses_to_quote_rather_than_assuming_one(): void
    {
        $journey = $this->publishedJourney();
        $this->configureExchangeRate(null);

        try {
            $this->pricing()->price($journey, JourneyBookingType::Group, 4);
            $this->fail('A journey was priced with no exchange rate configured.');
        } catch (JourneyBookingException $exception) {
            $this->assertSame(
                __('admin.journey_pricing.error_exchange_rate_not_configured'),
                $exception->getMessage(),
            );
        }

        // And a zero rate is treated as unconfigured rather than divided by.
        $this->configureExchangeRate('0.0000');
        $this->expectException(JourneyBookingException::class);
        $this->pricing()->price($journey, JourneyBookingType::Group, 4);
    }

    // ── The catalogue's "from" price and the admin preview ───────────────

    public function test_the_indicative_price_is_the_cheapest_size_the_journey_is_configured_for(): void
    {
        $journey = $this->publishedJourney();

        // Eight sharing a microbus is the cheapest per head while no minibus
        // is priced.
        $this->assertSame('113.00', $this->pricing()->lowestAdultPrice($journey));

        // Only the configured one-vehicle bands have automatic fares.
        $journey->forceFill(['minibus_cost_egp' => '14000.00'])->save();
        $this->assertSame('111.00', $this->pricing()->lowestAdultPrice($journey->fresh()));
    }

    public function test_an_unconfigured_journey_has_no_indicative_price_at_all(): void
    {
        // Null, never 0.00, and never the old catalogue figure.
        $this->assertNull($this->pricing()->lowestAdultPrice($this->unconfiguredJourney()));
    }

    public function test_the_preview_covers_every_supported_size_and_says_what_is_missing(): void
    {
        $journey = $this->publishedJourney();

        $rows = $this->pricing()->previewTable($journey);

        // Preview is 1–12; configured larger parties remain supported.
        $this->assertCount(12, $rows);
        $this->assertSame(1, $rows[0]['traveler_count']);
        $this->assertSame(12, $rows[11]['traveler_count']);

        // Priced where it can be.
        $this->assertSame('324.00', $rows[0]['price']->adultPriceUsd);
        // And explicitly unpriced where a cost is missing, rather than shown
        // as zero.
        $nineTravellers = $rows[8];
        $this->assertSame(9, $nineTravellers['traveler_count']);
        $this->assertNull($nineTravellers['price']);
        $this->assertSame(['minibus_cost_egp'], $nineTravellers['missing']);
    }

    public function test_a_markup_that_cannot_cover_the_day_shows_a_loss_rather_than_changing_the_price(): void
    {
        $journey = $this->publishedJourney();
        // Selling at cost: no markup at all.
        $journey->forceFill(['passenger_markups' => [4 => '0.00']])->save();

        $price = $this->pricing()->price($journey->fresh(), JourneyBookingType::Group, 4);

        // 24 000 ÷ 50 = 480, no markup, ÷ 4 = 120 per adult.
        $this->assertSame('120.00', $price->adultPriceUsd);
        $this->assertSame('0.00', $price->allAdultProfitUsd());

        // A real family of two adults, a child and an infant pays 300 against
        // a 480 cost. The warning says so; the price is NOT raised.
        $this->assertTrue($price->isLossMaking('300.00'));
        $this->assertSame('-180.00', $price->profitOnRevenue('300.00'));
        $this->assertSame('120.00', $price->adultPriceUsd);
    }

    public function test_the_public_payload_never_carries_costs_markup_or_the_exchange_rate(): void
    {
        $price = $this->pricing()->price($this->publishedJourney(), JourneyBookingType::Group, 4);

        $public = $price->toPublicArray();

        $this->assertSame(['booking_type', 'traveler_count', 'adult_price', 'currency'], array_keys($public));
        $this->assertSame('150.00', $public['adult_price']);

        // The snapshot, by contrast, carries all of it — that is its job.
        $snapshot = $price->toSnapshot();
        $this->assertSame('50.0000', $snapshot['egp_per_usd']);
        $this->assertSame('25.00', $snapshot['markup_percentage']);
        $this->assertSame('EGP', $snapshot['costs_egp']['currency']);
        $this->assertSame('24000.00', $snapshot['costs_egp']['total_cost']);
    }
}
