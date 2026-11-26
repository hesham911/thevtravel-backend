<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\CreateJourneyBooking;
use App\DTOs\Journeys\JourneyPriceQuote;
use App\Enums\Journeys\JourneyBookingType;
use App\Filament\Resources\JourneyBookingResource\Pages\ViewJourneyBooking;
use App\Http\Resources\Api\Public\Journeys\JourneyBookingAcknowledgementResource;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyBookingPricing;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Support\Journeys\QuoteSignature;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyChildDiscountPolicyTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->seedPermissions();
    }

    #[DataProvider('categoryParties')]
    public function test_both_booking_types_preserve_discounted_quotes_and_full_passenger_costs(
        string $type,
        int $adults,
        int $children,
        int $youngChildren,
        string $adultPrice,
        string $total,
        string $discount,
        string $profit,
        string $costEgp,
        string $costUsd,
    ): void {
        $journey = $this->publishedJourney();
        $party = [
            'booking_type' => $type,
            'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => $adults,
            'children_count' => $children,
            'young_children_count' => $youngChildren,
            'travelers_count' => $adults + $children + $youngChildren,
        ];

        $quote = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $party)
            ->assertOk()
            ->assertJsonPath('data.booking_type', $type)
            ->assertJsonPath('data.traveler_count', $party['travelers_count'])
            ->assertJsonPath('data.total', $total)
            ->assertJsonPath('data.base_adult_price', $adultPrice)
            ->assertJsonPath('data.adult_price', $adultPrice)
            ->assertJsonPath('data.age_policy.0.multiplier', '0')
            ->assertJsonPath('data.age_policy.0.price', '0.00')
            ->assertJsonPath('data.age_policy.1.multiplier', '0.5')
            ->assertJsonPath('data.age_policy.2.multiplier', '1')
            ->assertJsonMissingPath('data.cost_model')
            ->json('data');

        $this->postJson('/api/public/journey-bookings', [
            ...$party,
            'journey_id' => $journey->getKey(),
            'full_name' => 'Discount Policy Guest',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'quote_token' => $quote['quote_token'],
            'original_price_amount' => '9999.00',
        ])->assertCreated()->assertJsonPath('data.price.calculated_total', $total)
            ->assertJsonPath('data.children_count', $children + $youngChildren);

        $booking = JourneyBooking::query()->sole();
        $snapshot = $booking->original_price_breakdown;
        $this->assertSame($party['travelers_count'], $booking->traveler_count);
        $this->assertSame($party['travelers_count'], $booking->total_travellers);
        $this->assertSame($quote['vehicle_category'], $booking->vehicle_category->value);
        $this->assertSame($total, $booking->original_price_amount);
        $this->assertJsonStringEqualsJsonString(json_encode($quote['lines']), json_encode($snapshot['lines']));
        $this->assertJsonStringEqualsJsonString(json_encode($quote['age_policy']), json_encode($snapshot['policy']));
        $this->assertSame($discount, $snapshot['age_discount_total']);
        $this->assertSame($profit, $snapshot['profit']);
        $this->assertSame(str_starts_with($profit, '-'), $snapshot['loss_making']);
        $this->assertSame($costEgp, $booking->operating_cost_egp);
        $this->assertSame($costUsd, $booking->operating_cost_usd);
        $this->assertSame('50.0000', $booking->egp_per_usd_used);
        $this->assertSame($type === 'private' ? '35.00' : '25.00', $booking->markup_percentage_used);
        $this->assertSame(0, $booking->children()->count());
        foreach ($snapshot['lines'] as $line) {
            $this->assertArrayNotHasKey('age', $line);
        }

        $pricing = app(JourneyBookingPricing::class);
        $allAdults = $pricing->quote($journey, $party['travel_date'], $party['travelers_count'], bookingType: JourneyBookingType::from($type));
        $this->assertJsonStringEqualsJsonString(json_encode($allAdults->operating->toSnapshot()), json_encode($snapshot['cost_model']));
        $this->assertSame($total, $pricing->requote($booking)->total);
    }

    public static function categoryParties(): array
    {
        return [
            'private adults' => ['private', 3, 0, 0, '162.00', '486.00', '0.00', '126.00', '18000.00', '360.00'],
            'private children' => ['private', 2, 1, 0, '162.00', '405.00', '81.00', '45.00', '18000.00', '360.00'],
            'private young children' => ['private', 2, 0, 1, '162.00', '324.00', '162.00', '-36.00', '18000.00', '360.00'],
            'private all categories' => ['private', 1, 1, 1, '162.00', '243.00', '243.00', '-117.00', '18000.00', '360.00'],
            'group adults' => ['group', 4, 0, 0, '150.00', '600.00', '0.00', '120.00', '24000.00', '480.00'],
            'group children' => ['group', 3, 1, 0, '150.00', '525.00', '75.00', '45.00', '24000.00', '480.00'],
            'group young children' => ['group', 3, 0, 1, '150.00', '450.00', '150.00', '-30.00', '24000.00', '480.00'],
            'group all categories' => ['group', 2, 1, 1, '150.00', '375.00', '225.00', '-105.00', '24000.00', '480.00'],
        ];
    }

    #[DataProvider('legacyAgeBoundaries')]
    public function test_legacy_age_clients_receive_the_same_policy_at_category_boundaries(string $type, int $adults, int $age, string $total): void
    {
        $journey = $this->publishedJourney();

        $quote = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'booking_type' => $type,
            'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => $adults,
            'children' => [['age' => $age]],
        ])->assertOk()->assertJsonPath('data.total', $total)->json('data');

        $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'booking_type' => $type,
            'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => $adults,
            'children' => [['age' => $age]],
            'full_name' => 'Legacy Client Guest',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'quote_token' => $quote['quote_token'],
        ])->assertCreated()->assertJsonPath('data.price.calculated_total', $total);
        $booking = JourneyBooking::query()->sole();
        $this->assertSame($total, $booking->original_price_amount);
        $this->assertSame($age, $booking->children->sole()->age);
    }

    public static function legacyAgeBoundaries(): array
    {
        return [
            'private newborn' => ['private', 1, 0, '203.00'],
            'private age 4' => ['private', 1, 4, '203.00'],
            'private age 5' => ['private', 1, 5, '304.50'],
            'private age 12' => ['private', 1, 12, '304.50'],
            'private age 13' => ['private', 1, 13, '406.00'],
            'group newborn' => ['group', 3, 0, '450.00'],
            'group age 4' => ['group', 3, 4, '450.00'],
            'group age 5' => ['group', 3, 5, '525.00'],
            'group age 12' => ['group', 3, 12, '525.00'],
            'group age 13' => ['group', 3, 13, '600.00'],
        ];
    }

    public function test_a_full_fare_private_child_quote_is_rejected_without_creating_a_booking(): void
    {
        $journey = $this->publishedJourney();
        $date = now()->addDays(14)->toDateString();
        $quote = app(JourneyBookingPricing::class)->quote($journey, $date, 1, bookingType: JourneyBookingType::Private, childrenCount: 1, youngChildrenCount: 1);
        $fullFareQuote = new JourneyPriceQuote(
            total: '486.00',
            currency: $quote->currency,
            baseAdultPrice: $quote->baseAdultPrice,
            pricedForDate: $quote->pricedForDate,
            adultsCount: $quote->adultsCount,
            lines: array_map(fn (array $line): array => [...$line, 'unit_price' => '162.00', 'amount' => '162.00'], $quote->lines),
            policy: $quote->policy,
            children: [],
            bookingType: $quote->bookingType,
            travelerCount: $quote->travelerCount,
            operating: $quote->operating,
        );

        $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'booking_type' => 'private',
            'travel_date' => $date,
            'adults_count' => 1,
            'children_count' => 1,
            'young_children_count' => 1,
            'full_name' => 'Old Quote Guest',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'quote_token' => QuoteSignature::issue($journey, $fullFareQuote, []),
        ])->assertConflict();

        $this->assertDatabaseCount('journey_bookings', 0);
    }

    public function test_departure_costs_count_discounted_and_free_children_without_rewriting_the_snapshot(): void
    {
        $journey = $this->publishedJourney();
        $date = now()->addDays(14)->toDateString();
        $quote = app(JourneyBookingPricing::class)->quote($journey, $date, 2, bookingType: JourneyBookingType::Group, childrenCount: 1, youngChildrenCount: 1);
        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(), 'travel_date' => $date, 'booking_type' => 'group',
            'adults_count' => 2, 'children_count' => 1, 'young_children_count' => 1,
            'full_name' => 'Departure Guest', 'phone_country_code' => '+20', 'phone_number' => '1012345678',
            'quote_token' => QuoteSignature::issue($journey, $quote, []),
        ]);
        $snapshot = $booking->fresh()->original_price_breakdown;
        $departure = JourneyDeparture::factory()->for($journey)->on($date)->create();

        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertSame(4, $economics->passengerCount);
        $this->assertSame('375.00', $economics->revenueUsd);
        $this->assertSame('24000.00', $economics->estimatedCostEgp);
        $this->assertSame('480.00', $economics->estimatedCostUsd);
        $this->assertSame('-105.00', $economics->estimatedProfitUsd());
        $this->assertTrue($economics->isLossMaking());
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
    }

    public function test_historical_full_fare_private_snapshots_remain_unchanged_when_read_or_requoted(): void
    {
        $journey = $this->publishedJourney();
        $snapshot = [
            'total' => '486.00', 'base_adult_price' => '162.00',
            'category_counts' => ['children' => 1, 'young_children' => 1],
        ];
        $booking = JourneyBooking::factory()->for($journey)->create([
            'booking_type' => 'private', 'adults_count' => 1, 'children_count' => 2,
            'traveler_count' => 3, 'original_price_amount' => '486.00',
            'original_price_breakdown' => $snapshot,
        ]);
        $booking->refresh();
        $before = $booking->getRawOriginal();

        $response = (new JourneyBookingAcknowledgementResource($booking))->resolve();
        $freshQuote = app(JourneyBookingPricing::class)->requote($booking);

        $this->assertSame('486.00', $response['price']['calculated_total']);
        $this->assertSame('486.00', $booking->payablePrice());
        $this->assertSame('243.00', $freshQuote->total);
        $this->assertSame($before, $booking->fresh()->getRawOriginal());
    }

    public function test_historical_cent_based_prices_and_financial_snapshots_are_unchanged_by_requoting(): void
    {
        $journey = $this->publishedJourney();
        $snapshot = [
            'total' => '405.00', 'base_adult_price' => '202.50', 'profit' => '105.00',
            'cost_model' => ['rounding_policy' => 'unit-half-up-2dp-then-quantity', 'adult_price_usd' => '202.50'],
        ];
        $booking = JourneyBooking::factory()->for($journey)->create([
            'booking_type' => 'private', 'adults_count' => 2, 'children_count' => 0,
            'traveler_count' => 2, 'original_price_amount' => '405.00',
            'original_base_adult_price' => '202.50', 'original_price_breakdown' => $snapshot,
            'operating_cost_egp' => '15000.00', 'operating_cost_usd' => '300.00',
        ]);
        $before = $booking->fresh()->getRawOriginal();

        $response = (new JourneyBookingAcknowledgementResource($booking))->resolve();
        $freshQuote = app(JourneyBookingPricing::class)->requote($booking);

        $this->assertSame('405.00', $response['price']['calculated_total']);
        $this->assertSame('405.00', $booking->payablePrice());
        $this->assertSame('406.00', $freshQuote->total);
        $this->assertSame($before, $booking->fresh()->getRawOriginal());
    }

    public function test_filament_shows_the_discounted_private_amount_and_full_operating_cost(): void
    {
        $journey = $this->publishedJourney();
        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(), 'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'private', 'adults_count' => 1, 'children_count' => 1, 'young_children_count' => 1,
            'full_name' => 'Private Guest', 'phone_country_code' => '+20', 'phone_number' => '1012345678',
        ], $this->journeyAdmin());
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getKey()])
            ->assertOk()
            ->assertSee('243.00')
            ->assertSee('360.00')
            ->assertSee('-$117.00');

        $this->assertSame('18000.00', $booking->fresh()->operating_cost_egp);
    }
}
