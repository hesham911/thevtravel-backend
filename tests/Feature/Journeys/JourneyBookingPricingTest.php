<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CreateJourneyBooking;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Journeys\QuoteSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * What a journey costs, and what the booking keeps of that calculation.
 *
 * The adult price is now derived from the day's operating costs rather than
 * typed into the catalogue, so these tests assert the derived figure and
 * then the age policy applied on top of it. The age boundaries are still
 * checked one year either side of each band, because an off-by-one there is
 * the difference between a child travelling free and being charged half, and
 * nobody notices until a customer does.
 *
 * The reference prices these fixtures produce are in
 * RecordsJourneyBookings::publishedJourney().
 */
class JourneyBookingPricingTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    public function test_the_age_bands_price_each_child_on_their_own_age(): void
    {
        $journey = $this->publishedJourney();
        $pricing = app(JourneyBookingPricing::class);

        // Six travellers: a Group booking in a microbus, $125 per adult.
        $quote = $pricing->quote($journey, now()->addDays(10)->toDateString(), adultsCount: 2, children: [
            ['age' => 4],   // under 5 — free
            ['age' => 5],   // the first half-price year
            ['age' => 12],  // the last half-price year
            ['age' => 13],  // an adult fare from here on
        ], bookingType: JourneyBookingType::Group);

        $this->assertSame('125.00', $quote->baseAdultPrice);
        // 2 x 125 + 0 + 62.50 + 62.50 + 125
        $this->assertSame('500.00', $quote->total);
        $this->assertSame('USD', $quote->currency);

        $this->assertSame(
            ['infant', 'child', 'child', 'adult'],
            array_column($quote->children, 'age_band'),
        );
        $this->assertSame(
            ['0.00', '62.50', '62.50', '125.00'],
            array_column($quote->children, 'price_amount'),
        );
    }

    /**
     * The infants are free to the customer and NOT free to the operation.
     * This is the case that makes the distinction visible: the day costs the
     * same whoever is in the van.
     */
    public function test_an_infant_costs_the_operation_a_permit_and_a_lunch_while_paying_nothing(): void
    {
        $journey = $this->publishedJourney();

        $quote = app(JourneyBookingPricing::class)->quote(
            $journey,
            now()->addDays(10)->toDateString(),
            adultsCount: 2,
            children: [['age' => 7], ['age' => 2]],
            bookingType: JourneyBookingType::Group,
        );

        // Four travellers, so the four-traveller Group price applies even
        // though only two and a half fares are charged.
        $this->assertSame(4, $quote->travelerCount);
        $this->assertSame('150.00', $quote->baseAdultPrice);
        // 2 x 150 + 75 + 0 — the worked example from the approved policy.
        $this->assertSame('375.00', $quote->total);

        // The cost side counted all four heads: 9 000 microbus + 3 000 guide
        // + 4 x 3 000 permits and lunches.
        $this->assertSame('24000.00', $quote->operating->totalCostEgp);
        $this->assertSame('480.00', $quote->operating->totalCostUsd);

        // And the discount the operation granted is reported rather than
        // averaged away: 600 all-adult revenue less the 375 actually owed.
        $this->assertSame('225.00', $quote->ageDiscountTotal());
        $this->assertSame('-105.00', $quote->profit());
        $this->assertTrue($quote->isLossMaking());
    }

    public function test_a_birth_date_is_aged_against_the_travel_date_not_the_request_date(): void
    {
        $journey = $this->publishedJourney();
        $pricing = app(JourneyBookingPricing::class);

        // Four today, five by the time they travel: the journey date is
        // what decides, so this child is charged half rather than nothing.
        $fifthBirthday = now()->addDays(20)->toDateString();
        $dateOfBirth = now()->subYears(5)->addDays(20)->toDateString();

        $quote = $pricing->quote($journey, $fifthBirthday, adultsCount: 1, children: [
            ['date_of_birth' => $dateOfBirth],
        ], bookingType: JourneyBookingType::Private);

        $this->assertSame(5, $quote->children[0]['age']);
        $this->assertSame('child', $quote->children[0]['age_band']);
        $this->assertSame('date_of_birth', $quote->children[0]['age_source']);
        // Two travellers in a private car: $203 per adult, half for the child.
        $this->assertSame('304.50', $quote->total);
    }

    public function test_a_stated_age_is_recorded_as_stated_rather_than_derived(): void
    {
        $journey = $this->publishedJourney();

        $quote = app(JourneyBookingPricing::class)
            ->quote($journey, now()->addDays(30)->toDateString(), adultsCount: 1, children: [['age' => 7]], bookingType: JourneyBookingType::Private);

        $this->assertSame('stated', $quote->children[0]['age_source']);
        $this->assertNull($quote->children[0]['date_of_birth']);
    }

    /**
     * The replacement for the old "a journey with no price quotes nothing"
     * case. A journey with no operating costs is not quoted at zero AND not
     * quoted from its old catalogue number — it is refused, and the refusal
     * names what is missing.
     */
    public function test_a_journey_without_operating_costs_is_refused_rather_than_quoted(): void
    {
        $journey = $this->unconfiguredJourney();

        $this->expectException(JourneyBookingException::class);

        app(JourneyBookingPricing::class)->quote(
            $journey,
            now()->addDays(10)->toDateString(),
            adultsCount: 2,
            bookingType: JourneyBookingType::Private,
        );
    }

    public function test_the_old_catalogue_price_no_longer_influences_the_quote(): void
    {
        $journey = $this->publishedJourney('7800.00');

        $quote = app(JourneyBookingPricing::class)->quote(
            $journey,
            now()->addDays(10)->toDateString(),
            adultsCount: 3,
            bookingType: JourneyBookingType::Private,
        );

        // Derived from the costs, not from the 7 800 in the catalogue.
        $this->assertSame('162.00', $quote->baseAdultPrice);
        $this->assertSame('486.00', $quote->total);
    }

    public function test_the_booking_keeps_an_immutable_snapshot_of_the_calculation(): void
    {
        $journey = $this->publishedJourney();

        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => JourneyBookingType::Private->value,
            'adults_count' => 2,
            'children' => [['age' => 6]],
        ], $this->journeyAdmin());

        // Three travellers in a private car: $162 each, half for the child.
        $this->assertSame('405.00', $booking->original_price_amount);
        $this->assertSame('162.00', $booking->original_base_adult_price);
        $this->assertSame('USD', $booking->currency);
        $this->assertSame('405.00', $booking->original_price_breakdown['total']);
        $this->assertCount(1, $booking->children);
        $this->assertSame('81.00', $booking->children->first()->price_amount);

        // The whole reason the snapshot carries the cost inputs: the rate and
        // the markup it was priced at are facts about this booking.
        $this->assertSame('owner-cost-based-v3', $booking->pricing_model_version);
        $this->assertSame('50.0000', $booking->egp_per_usd_used);
        $this->assertSame('35.00', $booking->markup_percentage_used);
        $this->assertSame('18000.00', $booking->operating_cost_egp);
        $this->assertSame('360.00', $booking->operating_cost_usd);
        $this->assertSame('private', $booking->booking_type->value);
        $this->assertSame('private_car', $booking->vehicle_category->value);
        $this->assertSame(3, $booking->total_travellers);

        // The journey's own costs and the exchange rate moving afterwards
        // must not rewrite what this customer was quoted.
        $journey->forceFill(['private_vehicle_cost_egp' => '12000.00'])->save();
        $this->setExpense($journey, self::EXPENSE_GUIDE, '6000.00');
        $this->configureExchangeRate('30.0000');

        $fresh = $booking->fresh();
        $this->assertSame('405.00', $fresh->original_price_amount);
        $this->assertSame('162.00', $fresh->original_base_adult_price);
        $this->assertSame('50.0000', $fresh->egp_per_usd_used);
        $this->assertSame('18000.00', $fresh->operating_cost_egp);
    }

    public function test_a_price_sent_by_the_browser_is_never_stored(): void
    {
        $journey = $this->publishedJourney();

        $quote = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 1,
        ])->assertOk();

        $response = $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 1,
            'quote_token' => $quote->json('data.quote_token'),
            // Not part of the contract, and deliberately absurd.
            'final_price_amount' => '1.00',
            'original_price_amount' => '1.00',
        ]);

        $response->assertCreated();

        $booking = JourneyBooking::query()->latest('id')->firstOrFail();
        // One traveller in a private car at 35% markup: $324.
        $this->assertSame('324.00', $booking->original_price_amount);
        $this->assertNull($booking->final_price_amount);
    }

    /**
     * The other half of "never trust the browser": never charge the customer
     * a price they did not see either.
     */
    public function test_a_quote_that_has_since_changed_is_refused_rather_than_silently_repriced(): void
    {
        $journey = $this->publishedJourney();
        $travelDate = now()->addDays(14)->toDateString();

        $quote = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => $travelDate,
            'booking_type' => 'private',
            'adults_count' => 2,
        ])->assertOk();

        $this->assertSame('203.00', $quote->json('data.adult_price'));

        // The operation puts the guide's fee up while the form is open.
        $this->setExpense($journey, self::EXPENSE_GUIDE, '9000.00');

        $response = $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => $travelDate,
            'booking_type' => 'private',
            'adults_count' => 2,
            'quote_token' => $quote->json('data.quote_token'),
        ]);

        // 409, not 422: nothing they typed is wrong, and the frontend has to
        // be able to tell the two apart to show the right message.
        $response->assertStatus(409);
        $this->assertSame(0, JourneyBooking::query()->count());
    }

    public function test_a_booking_without_a_quote_token_is_refused_on_the_public_endpoint(): void
    {
        $journey = $this->publishedJourney();

        $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 2,
        ])->assertStatus(409);

        $this->assertSame(0, JourneyBooking::query()->count());
    }

    /**
     * A token for a different party is not a token for this one. Editing the
     * counts after the quote has to send the customer back for a new figure,
     * or the token would be a way to pay the two-traveller price for six.
     */
    public function test_a_token_issued_for_a_different_party_does_not_authorise_this_one(): void
    {
        $journey = $this->publishedJourney();
        $travelDate = now()->addDays(14)->toDateString();

        $quote = app(JourneyBookingPricing::class)->quote(
            $journey,
            $travelDate,
            adultsCount: 2,
            bookingType: JourneyBookingType::Private,
        );
        $token = QuoteSignature::issue($journey, $quote, []);

        $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => $travelDate,
            'booking_type' => 'group',
            'adults_count' => 6,
            'quote_token' => $token,
        ])->assertStatus(409);

        $this->assertSame(0, JourneyBooking::query()->count());
    }

    /**
     * A token issued from a journey held in memory must be honoured when the
     * booking endpoint reloads that same journey from the database.
     *
     * MySQL reorders the keys inside a JSON object when it stores one, so the
     * configured expenses come back in a different order than they went in.
     * The fingerprint used to hash the encoded snapshot directly, which made
     * those two identical configurations hash differently and refused the
     * booking with a stale-quote error although the price had not moved. The
     * customer saw the price they are being charged; the only thing that
     * changed was a storage engine's choice of key order.
     */
    public function test_a_quote_token_survives_the_journey_being_reloaded_from_the_database(): void
    {
        $journey = $this->publishedJourney();
        $travelDate = now()->addDays(14)->toDateString();

        $quote = app(JourneyBookingPricing::class)->quote(
            $journey,
            $travelDate,
            adultsCount: 4,
            bookingType: JourneyBookingType::Group,
        );
        $token = QuoteSignature::issue($journey, $quote, []);

        $reloaded = Journey::query()->findOrFail($journey->getKey());
        $fresh = app(JourneyBookingPricing::class)->quote(
            $reloaded,
            $travelDate,
            adultsCount: 4,
            bookingType: JourneyBookingType::Group,
        );

        $this->assertSame($quote->total, $fresh->total);
        $this->assertTrue(QuoteSignature::matches($token, $reloaded, $fresh, []));

        $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => $travelDate,
            'booking_type' => 'group',
            'adults_count' => 4,
            'quote_token' => $token,
        ])->assertStatus(201);

        $this->assertSame(1, JourneyBooking::query()->count());
    }

    /**
     * An administrator taking a booking on the phone is reading the price off
     * the same calculation as they type it, so there is no token to carry.
     */
    public function test_an_administrator_may_record_a_booking_without_a_quote_token(): void
    {
        $journey = $this->publishedJourney();

        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Called In',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => JourneyBookingType::Group->value,
            'adults_count' => 4,
        ], $this->journeyAdmin());

        $this->assertSame('600.00', $booking->original_price_amount);
        $this->assertSame(JourneyBooking::SOURCE_ADMIN, $booking->source);
    }
}
