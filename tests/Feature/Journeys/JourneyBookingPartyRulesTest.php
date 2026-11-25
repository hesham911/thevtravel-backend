<?php

namespace Tests\Feature\Journeys;

use App\Enums\ContentStatus;
use App\Models\JourneyBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The public contract's party rules: who may be sold what, and what the
 * endpoints refuse.
 *
 * Both endpoints are checked for each rule. A rule that held on the quote
 * and not on the booking would mean a customer could be shown a price the
 * booking refuses; one that held on the booking and not the quote would mean
 * showing them a price they cannot have.
 */
class JourneyBookingPartyRulesTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function party(array $overrides = []): array
    {
        return array_merge([
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 2,
        ], $overrides);
    }

    private function quote(array $overrides = [])
    {
        $journey = $this->publishedJourney();

        return $this->postJson(
            "/api/public/journeys/{$journey->slug}/price-quote",
            $this->party($overrides),
        );
    }

    // ── Booking type ─────────────────────────────────────────────────────

    public function test_the_booking_type_is_required_and_never_guessed(): void
    {
        $journey = $this->publishedJourney();

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => 2,
        ])->assertStatus(422)->assertJsonValidationErrors('booking_type');
    }

    public function test_an_unknown_booking_type_is_refused(): void
    {
        $this->quote(['booking_type' => 'coach'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_type');
    }

    // ── Party sizes ──────────────────────────────────────────────────────

    public function test_a_private_booking_accepts_one_to_three_travellers(): void
    {
        $this->quote(['adults_count' => 1])->assertOk();
        $this->quote(['adults_count' => 3])->assertOk();
        $this->quote(['adults_count' => 2, 'children' => [['age' => 8]]])->assertOk();
    }

    public function test_a_private_booking_of_four_travellers_is_refused_rather_than_made_a_group(): void
    {
        $this->quote(['adults_count' => 4])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_type');

        // Including when the fourth traveller is an infant: every traveller
        // occupies a seat.
        $this->quote(['adults_count' => 3, 'children' => [['age' => 1]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_type');
    }

    public function test_a_group_booking_below_four_travellers_is_refused(): void
    {
        $this->quote(['booking_type' => 'group', 'adults_count' => 3])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_type');

        $this->quote(['booking_type' => 'group', 'adults_count' => 2, 'children' => [['age' => 6]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('booking_type');
    }

    public function test_a_group_booking_above_sixteen_travellers_is_refused(): void
    {
        $this->quote([
            'booking_type' => 'group',
            'adults_count' => 10,
            'children' => array_fill(0, 7, ['age' => 20]),
        ])->assertStatus(422);
    }

    public function test_an_unaccompanied_child_is_refused(): void
    {
        $this->quote(['adults_count' => 0, 'children' => [['age' => 8]]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('adults_count');
    }

    public function test_a_negative_or_non_integer_count_is_refused(): void
    {
        $this->quote(['adults_count' => -1])->assertStatus(422)->assertJsonValidationErrors('adults_count');
        $this->quote(['adults_count' => 'two'])->assertStatus(422)->assertJsonValidationErrors('adults_count');
        $this->quote(['children' => [['age' => -1]]])->assertStatus(422);
    }

    /**
     * A client may send a total; it is checked against the party rather than
     * used as it. A silent mismatch would mean the two sides are looking at
     * different parties and neither knows.
     */
    public function test_a_stated_traveller_total_that_disagrees_with_the_party_is_refused(): void
    {
        $this->quote(['adults_count' => 2, 'children' => [['age' => 8]], 'travelers_count' => 5])
            ->assertStatus(422)
            ->assertJsonValidationErrors('travelers_count');

        // And accepted when it agrees.
        $this->quote(['adults_count' => 2, 'children' => [['age' => 8]], 'travelers_count' => 3])
            ->assertOk();
    }

    // ── The quote endpoint's answer ──────────────────────────────────────

    public function test_the_quote_names_the_type_the_party_and_the_vehicle(): void
    {
        $journey = $this->publishedJourney();

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'group',
            'adults_count' => 4,
        ])
            ->assertOk()
            ->assertJsonPath('data.booking_type', 'group')
            ->assertJsonPath('data.traveler_count', 4)
            ->assertJsonPath('data.vehicle_category', 'microbus')
            ->assertJsonPath('data.adult_price', '150.00')
            ->assertJsonPath('data.total', '600.00')
            ->assertJsonStructure(['data' => ['quote_token', 'quote_expires_in_minutes']]);
    }

    public function test_a_journey_without_configured_costs_is_refused_by_the_quote_endpoint(): void
    {
        $journey = $this->unconfiguredJourney();

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 2,
        ])->assertStatus(422);
    }

    public function test_a_nine_traveller_group_is_refused_while_no_minibus_is_priced(): void
    {
        $journey = $this->publishedJourney();

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'group',
            'adults_count' => 9,
        ])->assertStatus(422);

        // And accepted once it is.
        $journey->forceFill(['minibus_cost_egp' => '14000.00'])->save();

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'group',
            'adults_count' => 9,
        ])
            ->assertOk()
            ->assertJsonPath('data.vehicle_category', 'minibus')
            ->assertJsonPath('data.adult_price', '123.00');
    }

    public function test_an_unpublished_journey_cannot_be_quoted(): void
    {
        $journey = $this->publishedJourney();
        $journey->forceFill(['status' => ContentStatus::Draft])->save();

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $this->party())
            ->assertStatus(404);
    }

    public function test_a_past_travel_date_is_refused(): void
    {
        $this->quote(['travel_date' => now()->subDay()->toDateString()])
            ->assertStatus(422)
            ->assertJsonValidationErrors('travel_date');
    }

    // ── The booking itself ───────────────────────────────────────────────

    public function test_a_booking_is_recorded_as_pending_for_an_administrator_to_confirm(): void
    {
        $journey = $this->publishedJourney();
        $travelDate = now()->addDays(14)->toDateString();

        $quote = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => $travelDate,
            'booking_type' => 'group',
            'adults_count' => 4,
        ])->assertOk();

        $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => $travelDate,
            'booking_type' => 'group',
            'adults_count' => 4,
            'quote_token' => $quote->json('data.quote_token'),
        ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.price.calculated_total', '600.00');

        $booking = JourneyBooking::query()->latest('id')->firstOrFail();

        $this->assertSame('group', $booking->booking_type->value);
        $this->assertSame('microbus', $booking->vehicle_category->value);
        $this->assertSame(4, $booking->traveler_count);
        // Not yet on any departure: merging is an administrator's decision.
        $this->assertNull($booking->journey_departure_id);
    }

    public function test_the_booking_endpoint_enforces_the_same_party_rules_as_the_quote(): void
    {
        $journey = $this->publishedJourney();

        $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(14)->toDateString(),
            'booking_type' => 'group',
            'adults_count' => 2,
        ])->assertStatus(422)->assertJsonValidationErrors('booking_type');

        $this->assertSame(0, JourneyBooking::query()->count());
    }
}
