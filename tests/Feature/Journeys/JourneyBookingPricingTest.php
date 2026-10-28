<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CreateJourneyBooking;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyBookingPricing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * What a journey costs, and what the booking keeps of that calculation.
 *
 * The age boundaries are checked one year either side of each band, because
 * an off-by-one here is the difference between a child travelling free and
 * being charged half, and nobody notices until a customer does.
 */
class JourneyBookingPricingTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    public function test_the_age_bands_price_each_child_on_their_own_age(): void
    {
        $journey = $this->publishedJourney('3200.00');
        $pricing = app(JourneyBookingPricing::class);

        $quote = $pricing->quote($journey, now()->addDays(10)->toDateString(), adultsCount: 2, children: [
            ['age' => 4],   // under 5 — free
            ['age' => 5],   // the first half-price year
            ['age' => 12],  // the last half-price year
            ['age' => 13],  // an adult fare from here on
        ]);

        $this->assertSame('3200.00', $quote->baseAdultPrice);
        // 2 adults + 0 + 1600 + 1600 + 3200
        $this->assertSame('12800.00', $quote->total);
        $this->assertSame('USD', $quote->currency);

        $this->assertSame(
            ['infant', 'child', 'child', 'adult'],
            array_column($quote->children, 'age_band'),
        );
        $this->assertSame(
            ['0.00', '1600.00', '1600.00', '3200.00'],
            array_column($quote->children, 'price_amount'),
        );
    }

    public function test_a_birth_date_is_aged_against_the_travel_date_not_the_request_date(): void
    {
        $journey = $this->publishedJourney('3200.00');
        $pricing = app(JourneyBookingPricing::class);

        // Four today, five by the time they travel: the journey date is
        // what decides, so this child is charged half rather than nothing.
        $fifthBirthday = now()->addDays(20)->toDateString();
        $dateOfBirth = now()->subYears(5)->addDays(20)->toDateString();

        $quote = $pricing->quote($journey, $fifthBirthday, adultsCount: 1, children: [
            ['date_of_birth' => $dateOfBirth],
        ]);

        $this->assertSame(5, $quote->children[0]['age']);
        $this->assertSame('child', $quote->children[0]['age_band']);
        $this->assertSame('date_of_birth', $quote->children[0]['age_source']);
        $this->assertSame('4800.00', $quote->total);
    }

    public function test_a_stated_age_is_recorded_as_stated_rather_than_derived(): void
    {
        $journey = $this->publishedJourney('1000.00');

        $quote = app(JourneyBookingPricing::class)
            ->quote($journey, now()->addDays(30)->toDateString(), adultsCount: 1, children: [['age' => 7]]);

        $this->assertSame('stated', $quote->children[0]['age_source']);
        $this->assertNull($quote->children[0]['date_of_birth']);
    }

    public function test_a_journey_with_no_price_quotes_nothing_rather_than_zero(): void
    {
        $journey = $this->publishedJourney(null);

        $quote = app(JourneyBookingPricing::class)
            ->quote($journey, now()->addDays(10)->toDateString(), adultsCount: 2);

        // Null, never "0.00": a journey nobody has priced is not free.
        $this->assertNull($quote->total);
        $this->assertNull($quote->baseAdultPrice);
        $this->assertTrue($quote->isPriceOnRequest());
    }

    public function test_the_booking_keeps_an_immutable_snapshot_of_the_calculation(): void
    {
        $journey = $this->publishedJourney('3200.00');

        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => 2,
            'children' => [['age' => 6]],
        ]);

        $this->assertSame('8000.00', $booking->original_price_amount);
        $this->assertSame('3200.00', $booking->original_base_adult_price);
        $this->assertSame('USD', $booking->currency);
        $this->assertSame('8000.00', $booking->original_price_breakdown['total']);
        $this->assertCount(1, $booking->children);
        $this->assertSame('1600.00', $booking->children->first()->price_amount);

        // The journey's own price moving afterwards must not rewrite what
        // this customer was quoted.
        $journey->forceFill(['base_adult_price' => '5000.00'])->save();

        $this->assertSame('8000.00', $booking->fresh()->original_price_amount);
    }

    public function test_a_price_sent_by_the_browser_is_never_stored(): void
    {
        $journey = $this->publishedJourney('3200.00');

        $response = $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => 1,
            // Not part of the contract, and deliberately absurd.
            'final_price_amount' => '1.00',
            'original_price_amount' => '1.00',
        ]);

        $response->assertCreated();

        $booking = JourneyBooking::query()->latest('id')->firstOrFail();
        $this->assertSame('3200.00', $booking->original_price_amount);
        $this->assertNull($booking->final_price_amount);
    }
}
