<?php

namespace Tests\Feature\Transportation;

use App\Enums\Transportation\TransportationBookingStatus;
use App\Enums\Transportation\TripType;
use App\Models\Driver;
use App\Models\TransportationBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The public transportation endpoint: what a guest may submit, what is
 * rejected, and what the response is allowed to say back.
 */
class GuestTransportationBookingApiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/public/transportation-bookings';

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function oneWayPayload(array $overrides = []): array
    {
        return array_merge([
            'full_name' => 'Nadia Farouk',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'email' => 'nadia@example.com',
            'notes' => 'Please call on arrival.',
            'pickup_location' => 'Cairo International Airport, Terminal 3',
            'dropoff_location' => 'Four Seasons Nile Plaza',
            'address_details' => 'Meet at arrivals gate 4',
            'pickup_at' => now()->addDays(3)->setTime(9, 30)->toDateTimeString(),
            'trip_type' => TripType::OneWay->value,
            'adults_count' => 2,
            'children_count' => 1,
            'young_children_count' => 0,
            'luggage_count' => 3,
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function returnPayload(array $overrides = []): array
    {
        return array_merge($this->oneWayPayload([
            'trip_type' => TripType::Return->value,
            'return_at' => now()->addDays(3)->setTime(18, 0)->toDateTimeString(),
            'return_dropoff_location' => 'Cairo International Airport, Terminal 3',
        ]), $overrides);
    }

    // ── Submission ──────────────────────────────────────────────────────────

    public function test_a_guest_can_submit_a_one_way_request(): void
    {
        $response = $this->postJson(self::ENDPOINT, $this->oneWayPayload());

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', TransportationBookingStatus::Pending->value)
            ->assertJsonPath('data.trip_type', TripType::OneWay->value)
            ->assertJsonStructure(['data' => ['reference', 'status', 'pickup_at', 'submitted_at']]);

        $booking = TransportationBooking::sole();

        $this->assertSame(TransportationBookingStatus::Pending, $booking->status);
        $this->assertSame(TripType::OneWay, $booking->trip_type);
        $this->assertSame('Nadia Farouk', $booking->customer_full_name);
        $this->assertNull($booking->return_at);
        $this->assertNull($booking->driver_id);
        $this->assertNull($booking->confirmed_price_usd);
    }

    public function test_the_acknowledgement_reports_the_booking_as_pending_review(): void
    {
        $response = $this->postJson(self::ENDPOINT, $this->oneWayPayload());

        $this->assertSame(
            TransportationBookingStatus::Pending->value,
            $response->json('data.status'),
        );
        $this->assertSame(__('api.transportation.submitted'), $response->json('message'));
    }

    public function test_the_response_carries_the_public_reference_and_nothing_internal(): void
    {
        $response = $this->postJson(self::ENDPOINT, $this->oneWayPayload());

        $reference = $response->json('data.reference');

        $this->assertNotEmpty($reference);
        $this->assertSame($reference, TransportationBooking::sole()->reference);

        // Nothing operational, financial or internal may leave through this
        // endpoint, and neither may the row id.
        foreach (['id', 'driver', 'driver_id', 'confirmed_price_usd', 'admin_notes', 'customer_notes'] as $forbidden) {
            $this->assertArrayNotHasKey($forbidden, $response->json('data'));
        }
    }

    public function test_a_guest_can_submit_a_return_request(): void
    {
        $this->postJson(self::ENDPOINT, $this->returnPayload())->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame(TripType::Return, $booking->trip_type);
        $this->assertNotNull($booking->return_at);
        $this->assertSame('Cairo International Airport, Terminal 3', $booking->return_dropoff_location);
    }

    public function test_a_return_request_without_a_return_drop_off_falls_back_to_the_pickup(): void
    {
        $this->postJson(self::ENDPOINT, $this->returnPayload(['return_dropoff_location' => null]))
            ->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertNull($booking->return_dropoff_location);
        $this->assertSame($booking->pickup_location, $booking->effectiveReturnDropoffLocation());
    }

    public function test_a_waiting_and_return_request_stores_the_waiting_duration(): void
    {
        $this->postJson(self::ENDPOINT, $this->returnPayload([
            'driver_waiting_requested' => true,
            'estimated_waiting_minutes' => 120,
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertTrue($booking->driver_waiting_requested);
        $this->assertSame(120, $booking->estimated_waiting_minutes);
    }

    public function test_the_phone_number_is_normalized_to_e164(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'phone_country_code' => '20',
            'phone_number' => '101 234 5678',
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame('+201012345678', $booking->customer_phone_e164);
        $this->assertSame('+20', $booking->customer_phone_country_code);
        $this->assertSame('1012345678', $booking->customer_phone_number);
    }

    public function test_the_whatsapp_link_uses_the_normalized_number(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload())->assertCreated();

        $this->assertSame('https://wa.me/201012345678', TransportationBooking::sole()->whatsapp_url);
    }

    public function test_two_requests_get_different_references(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload())->assertCreated();
        $this->postJson(self::ENDPOINT, $this->oneWayPayload())->assertCreated();

        $this->assertCount(2, TransportationBooking::pluck('reference')->unique());
    }

    // ── Frontend form compatibility ────────────────────────────────────────

    public function test_an_iso_8601_pickup_with_an_offset_is_stored_as_the_same_instant(): void
    {
        // A browser form that serializes a local time keeps its offset. The
        // instant it names must survive, not the wall-clock digits.
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'pickup_at' => now()->addDays(5)->setTime(9, 30)->format('Y-m-d\\T').'09:30:00+02:00',
        ]))->assertCreated();

        $this->assertSame('07:30:00', TransportationBooking::sole()->pickup_at->format('H:i:s'));
    }

    public function test_an_iso_8601_return_with_an_offset_is_stored_as_the_same_instant(): void
    {
        $day = now()->addDays(5)->format('Y-m-d');

        $this->postJson(self::ENDPOINT, $this->returnPayload([
            'pickup_at' => $day.'T09:30:00+02:00',
            'return_at' => $day.'T18:00:00+02:00',
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame('07:30:00', $booking->pickup_at->format('H:i:s'));
        $this->assertSame('16:00:00', $booking->return_at->format('H:i:s'));
    }

    public function test_an_offset_free_pickup_is_taken_at_face_value(): void
    {
        $pickup = now()->addDays(5)->setTime(9, 30);

        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'pickup_at' => $pickup->toDateTimeString(),
        ]))->assertCreated();

        $this->assertSame('09:30:00', TransportationBooking::sole()->pickup_at->format('H:i:s'));
    }

    public function test_counts_and_flags_submitted_as_strings_are_accepted(): void
    {
        // An HTML form posts everything as a string; a JSON client may send
        // "1"/"0" for a checkbox. Neither should be a validation error.
        $this->postJson(self::ENDPOINT, $this->returnPayload([
            'adults_count' => '2',
            'children_count' => '1',
            'young_children_count' => '0',
            'luggage_count' => '3',
            'driver_waiting_requested' => '1',
            'estimated_waiting_minutes' => '90',
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame(2, $booking->adults_count);
        $this->assertSame(1, $booking->children_count);
        $this->assertTrue($booking->driver_waiting_requested);
        $this->assertSame(90, $booking->estimated_waiting_minutes);
    }

    public function test_empty_strings_for_optional_fields_are_accepted(): void
    {
        // An untouched input in a multi-step form arrives as "", not as a
        // missing key — including the return fields on a one-way trip and
        // the waiting duration with the box unticked.
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'email' => '',
            'notes' => '',
            'address_details' => '',
            'return_at' => '',
            'return_dropoff_location' => '',
            'driver_waiting_requested' => '0',
            'estimated_waiting_minutes' => '',
            'luggage_count' => '',
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertNull($booking->customer_email);
        $this->assertNull($booking->return_at);
        $this->assertFalse($booking->driver_waiting_requested);
        $this->assertNull($booking->estimated_waiting_minutes);
        $this->assertNull($booking->luggage_count);
    }

    public function test_a_waiting_request_without_a_duration_is_accepted(): void
    {
        // The duration is optional even when waiting is asked for: the guest
        // may not know how long they will be.
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'driver_waiting_requested' => true,
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertTrue($booking->driver_waiting_requested);
        $this->assertNull($booking->estimated_waiting_minutes);
    }

    // ── Validation ─────────────────────────────────────────────────────────

    public function test_the_contact_and_trip_fields_are_required(): void
    {
        $this->postJson(self::ENDPOINT, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'full_name',
                'phone_country_code',
                'phone_number',
                'pickup_location',
                'dropoff_location',
                'pickup_at',
                'trip_type',
                'adults_count',
            ]);
    }

    public function test_a_pickup_time_in_the_past_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'pickup_at' => now()->subHour()->toDateTimeString(),
        ]))->assertStatus(422)->assertJsonValidationErrors(['pickup_at']);
    }

    public function test_an_unknown_trip_type_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload(['trip_type' => 'round_the_world']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['trip_type']);
    }

    public function test_a_return_trip_without_a_return_time_is_rejected(): void
    {
        $payload = $this->returnPayload();
        unset($payload['return_at']);

        $this->postJson(self::ENDPOINT, $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['return_at']);
    }

    public function test_a_return_time_before_the_pickup_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->returnPayload([
            'return_at' => now()->addDays(3)->setTime(8, 0)->toDateTimeString(),
        ]))->assertStatus(422)->assertJsonValidationErrors(['return_at']);
    }

    public function test_return_details_on_a_one_way_trip_are_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'return_at' => now()->addDays(4)->toDateTimeString(),
        ]))->assertStatus(422)->assertJsonValidationErrors(['return_at']);

        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'return_dropoff_location' => 'Somewhere else',
        ]))->assertStatus(422)->assertJsonValidationErrors(['return_dropoff_location']);
    }

    public function test_a_waiting_duration_without_a_waiting_request_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'estimated_waiting_minutes' => 60,
        ]))->assertStatus(422)->assertJsonValidationErrors(['estimated_waiting_minutes']);

        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'driver_waiting_requested' => false,
            'estimated_waiting_minutes' => 60,
        ]))->assertStatus(422)->assertJsonValidationErrors(['estimated_waiting_minutes']);
    }

    public function test_a_waiting_duration_outside_the_allowed_range_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'driver_waiting_requested' => true,
            'estimated_waiting_minutes' => 2,
        ]))->assertStatus(422)->assertJsonValidationErrors(['estimated_waiting_minutes']);

        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'driver_waiting_requested' => true,
            'estimated_waiting_minutes' => 5000,
        ]))->assertStatus(422)->assertJsonValidationErrors(['estimated_waiting_minutes']);
    }

    public function test_a_party_with_no_adult_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload(['adults_count' => 0]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['adults_count']);
    }

    // ── Locations ───────────────────────────────────────────────────────────
    // The address text is what a guest reads and what the dispatcher quotes;
    // the coordinates are the exact point, stored only when the guest placed
    // a pin on the map.

    public function test_the_chosen_map_points_are_stored_with_the_addresses(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'pickup_latitude' => 30.1219,
            'pickup_longitude' => 31.4056,
            'dropoff_latitude' => 30.0356,
            'dropoff_longitude' => 31.229,
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame(30.1219, $booking->pickup_latitude);
        $this->assertSame(31.4056, $booking->pickup_longitude);
        $this->assertSame(30.0356, $booking->dropoff_latitude);
        $this->assertSame(31.229, $booking->dropoff_longitude);
        $this->assertSame('Cairo International Airport, Terminal 3', $booking->pickup_location);
    }

    /**
     * A guest who typed an address instead of dropping a pin is an ordinary
     * booking: no coordinates are invented for them, and the address stands
     * on its own.
     */
    public function test_a_booking_without_map_points_stores_none(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload())->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertNull($booking->pickup_latitude);
        $this->assertNull($booking->pickup_longitude);
        $this->assertNull($booking->dropoff_latitude);
        $this->assertNull($booking->dropoff_longitude);
        $this->assertNull($booking->pickupCoordinates());
    }

    public function test_pickup_and_dropoff_points_are_independent(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'pickup_latitude' => 30.1219,
            'pickup_longitude' => 31.4056,
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame(30.1219, $booking->pickup_latitude);
        $this->assertNull($booking->dropoff_latitude);
        $this->assertNotNull($booking->pickupCoordinates());
        $this->assertNull($booking->dropoffCoordinates());
    }

    /**
     * Half a coordinate is not a point. Accepting a latitude with no
     * longitude would store something that cannot be shown on a map and
     * cannot be driven to.
     */
    public function test_half_a_coordinate_pair_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload(['pickup_latitude' => 30.1219]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pickup_longitude']);

        $this->postJson(self::ENDPOINT, $this->oneWayPayload(['dropoff_longitude' => 31.229]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['dropoff_latitude']);
    }

    public function test_a_point_off_the_globe_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'pickup_latitude' => 120,
            'pickup_longitude' => 31.4056,
        ]))->assertStatus(422)->assertJsonValidationErrors(['pickup_latitude']);
    }

    // ── Traveller categories ────────────────────────────────────────────────
    // Adults are over 12, children are 5 to 12 inclusive, young children are
    // under 5 — see App\Enums\Transportation\TravelerCategory. The three are
    // contiguous and non-overlapping, so a party is stored once per traveller.

    public function test_the_three_traveller_categories_are_each_stored_once(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'adults_count' => 2,
            'children_count' => 3,
            'young_children_count' => 1,
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame(2, $booking->adults_count);
        $this->assertSame(3, $booking->children_count);
        $this->assertSame(1, $booking->young_children_count);
        $this->assertSame(6, $booking->total_passengers);
    }

    /**
     * The under-fives used to be submitted as `infants_count`. A client built
     * against that contract must keep working, and its count must land in the
     * single young-children column rather than being dropped or added to the
     * children.
     */
    public function test_the_legacy_infants_count_field_is_still_accepted(): void
    {
        $payload = $this->oneWayPayload(['children_count' => 2]);
        unset($payload['young_children_count']);
        $payload['infants_count'] = 1;

        $this->postJson(self::ENDPOINT, $payload)->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame(2, $booking->children_count);
        $this->assertSame(1, $booking->young_children_count);
    }

    /**
     * Both keys at once is a client mid-migration, not a party with two
     * groups of small children: the current field wins and the count is
     * stored exactly once.
     */
    public function test_the_new_field_wins_when_both_are_submitted(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'young_children_count' => 2,
            'infants_count' => 5,
        ]))->assertCreated();

        $this->assertSame(2, TransportationBooking::sole()->young_children_count);
    }

    public function test_a_young_children_count_above_the_limit_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload(['young_children_count' => 11]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['young_children_count']);
    }

    public function test_a_malformed_phone_number_is_rejected(): void
    {
        $this->postJson(self::ENDPOINT, $this->oneWayPayload(['phone_number' => 'call-me']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone_number']);

        $this->postJson(self::ENDPOINT, $this->oneWayPayload(['phone_country_code' => 'EG']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone_country_code']);
    }

    // ── Administrative-field protection ────────────────────────────────────

    public function test_administrative_fields_in_the_payload_are_ignored(): void
    {
        $driver = Driver::factory()->create();

        $this->postJson(self::ENDPOINT, $this->oneWayPayload([
            'status' => TransportationBookingStatus::Confirmed->value,
            'reference' => 'TRF-HACKED1',
            'confirmed_price_usd' => 1,
            'price_currency' => 'EUR',
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'driver_commission_percentage' => 90,
            'admin_notes' => 'Give me a discount',
            'confirmed_at' => now()->toDateTimeString(),
            'completed_at' => now()->toDateTimeString(),
        ]))->assertCreated();

        $booking = TransportationBooking::sole();

        $this->assertSame(TransportationBookingStatus::Pending, $booking->status);
        $this->assertNotSame('TRF-HACKED1', $booking->reference);
        $this->assertNull($booking->confirmed_price_usd);
        $this->assertSame('USD', $booking->price_currency);
        $this->assertNull($booking->driver_id);
        $this->assertNull($booking->completed_driver_id);
        $this->assertNull($booking->driver_commission_percentage);
        $this->assertNull($booking->admin_notes);
        $this->assertNull($booking->confirmed_at);
        $this->assertNull($booking->completed_at);
    }

    public function test_the_endpoint_needs_no_authentication(): void
    {
        $this->assertGuest();

        $this->postJson(self::ENDPOINT, $this->oneWayPayload())->assertCreated();
    }

    // ── Rate limiting ──────────────────────────────────────────────────────

    public function test_the_endpoint_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(self::ENDPOINT, $this->oneWayPayload())->assertCreated();
        }

        $this->postJson(self::ENDPOINT, $this->oneWayPayload())->assertStatus(429);
    }
}
