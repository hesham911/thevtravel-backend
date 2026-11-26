<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CompleteJourneyBooking;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\OverrideJourneyBookingPrice;
use App\Actions\Journeys\UpdateJourneyBookingSchedule;
use App\Enums\ContentStatus;
use App\Enums\Journeys\DriverCompensationType;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\TourGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * A journey booking from request to completion, and the refusals along the
 * way.
 *
 * The cases that matter most here are the ones that keep money honest:
 * confirming does not pay anybody, completing freezes what the driver
 * earned, and a cancellation destroys nothing.
 */
class JourneyBookingLifecycleTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    public function test_a_guest_request_is_recorded_as_pending_with_no_assignments(): void
    {
        $journey = $this->publishedJourney();
        $travelDate = now()->addDays(10)->toDateString();

        // The guest sees a price first, and sends back the token proving
        // which one. Three travellers in a private car: $162 each, half for
        // the six-year-old.
        $quote = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", [
            'travel_date' => $travelDate,
            'booking_type' => 'private',
            'adults_count' => 2,
            'children' => [['age' => 6]],
        ])->assertOk();

        $response = $this->postJson('/api/public/journey-bookings', [
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'email' => 'ada@example.com',
            'notes' => 'We would like an early start.',
            'travel_date' => $travelDate,
            'booking_type' => 'private',
            'adults_count' => 2,
            'children' => [['age' => 6]],
            'quote_token' => $quote->json('data.quote_token'),
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.price.calculated_total', '405.00')
            ->assertJsonPath('data.price.currency', 'USD');

        $booking = JourneyBooking::query()->latest('id')->firstOrFail();

        $this->assertSame(JourneyBooking::SOURCE_PUBLIC, $booking->source);
        $this->assertNull($booking->driver_id);
        $this->assertNull($booking->tour_guide_id);
        $this->assertNull($booking->confirmed_at);
        // The acknowledgement never carries the review token.
        $response->assertJsonMissing(['review_token' => $booking->review_token]);
    }

    public function test_an_admin_created_booking_uses_the_same_pricing_and_rules(): void
    {
        $journey = $this->publishedJourney();
        $admin = $this->journeyAdmin();

        $booking = app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Called In',
            'phone_country_code' => '+20',
            'phone_number' => '1098765432',
            'travel_date' => now()->addDays(3)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 1,
            'children' => [['age' => 10]],
            'admin_notes' => 'Phoned the office.',
        ], $admin);

        $this->assertSame(JourneyBooking::SOURCE_ADMIN, $booking->source);
        // Two travellers in a private car: $203.00 each, half for the
        // ten-year-old.
        $this->assertSame('304.50', $booking->original_price_amount);
        $this->assertSame('Phoned the office.', $booking->admin_notes);
        $this->assertSame($admin->getKey(), $booking->created_by_admin_id);
    }

    public function test_a_draft_journey_cannot_be_booked_by_anybody(): void
    {
        $journey = $this->publishedJourney();
        $journey->forceFill(['status' => ContentStatus::Draft])->save();

        $this->expectException(JourneyBookingException::class);

        app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Ada Lovelace',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addDays(10)->toDateString(),
            'booking_type' => 'private',
            'adults_count' => 1,
        ], $this->journeyAdmin());
    }

    public function test_a_price_override_records_the_reason_and_keeps_the_original(): void
    {
        $booking = JourneyBooking::factory()->create(['original_price_amount' => '8000.00']);
        $admin = $this->journeyAdmin();

        $updated = app(OverrideJourneyBookingPrice::class)
            ->handle($booking, $admin, '7000.00', 'Returning customer discount.');

        $this->assertSame('8000.00', $updated->original_price_amount);
        $this->assertSame('7000.00', $updated->final_price_amount);
        $this->assertSame('-1000.00', $updated->price_difference);
        $this->assertSame('Returning customer discount.', $updated->price_override_reason);
        $this->assertSame($admin->getKey(), $updated->price_overridden_by_admin_id);
        $this->assertNotNull($updated->price_overridden_at);
    }

    public function test_a_price_override_without_a_reason_is_refused(): void
    {
        $booking = JourneyBooking::factory()->create();

        $this->expectException(JourneyBookingException::class);

        app(OverrideJourneyBookingPrice::class)->handle($booking, $this->journeyAdmin(), '7000.00', '   ');
    }

    public function test_the_agreed_price_is_locked_once_the_booking_is_confirmed(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();

        $this->expectException(JourneyBookingException::class);

        app(OverrideJourneyBookingPrice::class)->handle($booking, $this->journeyAdmin(), '1.00', 'Too late.');
    }

    public function test_the_travel_date_can_be_moved_before_confirmation_and_not_after(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->create();
        $requested = $booking->requested_travel_date->toDateString();
        $newDate = now()->addDays(45)->toDateString();

        $moved = app(UpdateJourneyBookingSchedule::class)->handle($booking, $admin, $newDate);

        $this->assertSame($newDate, $moved->travel_date->toDateString());
        // What the customer originally asked for stays answerable.
        $this->assertSame($requested, $moved->requested_travel_date->toDateString());

        $confirmed = JourneyBooking::factory()->confirmed()->create();

        $this->expectException(JourneyBookingException::class);
        app(UpdateJourneyBookingSchedule::class)->handle($confirmed, $admin, $newDate);
    }

    public function test_confirming_needs_a_price_a_driver_and_a_guide(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->create();

        try {
            app(ConfirmJourneyBooking::class)->handle($booking, $admin);
            $this->fail('A booking with no driver was confirmed.');
        } catch (JourneyBookingException) {
            // Expected: no driver yet.
        }

        app(AssignJourneyDriver::class)->handle($booking, $admin, Driver::factory()->create(), [
            'compensation_type' => DriverCompensationType::Fixed->value,
            'amount' => '400.00',
        ]);

        try {
            app(ConfirmJourneyBooking::class)->handle($booking->refresh(), $admin);
            $this->fail('A booking with no tour guide was confirmed.');
        } catch (JourneyBookingException) {
            // Expected: no guide yet.
        }

        app(AssignTourGuide::class)->handle($booking->refresh(), $admin, TourGuide::factory()->create(), [
            'fee_amount' => '600.00',
        ]);

        $confirmed = app(ConfirmJourneyBooking::class)->handle($booking->refresh(), $admin);

        $this->assertSame(JourneyBookingStatus::Confirmed, $confirmed->status);
        // The quote becomes the agreed price when nobody moved it.
        $this->assertSame($confirmed->original_price_amount, $confirmed->final_price_amount);
        // Confirming pays nobody.
        $this->assertNull($confirmed->tour_guide_paid_at);
        $this->assertFalse($confirmed->isCustomerCollected());
    }

    public function test_completing_freezes_the_driver_and_what_they_earned(): void
    {
        $driver = Driver::factory()->create();
        $other = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()->create([
            'driver_id' => $driver->getKey(),
            'final_price_amount' => '8000.00',
            'driver_compensation_type' => DriverCompensationType::Percentage,
            'driver_compensation_amount' => null,
            'driver_compensation_percentage' => '12.50',
        ]);

        $completed = app(CompleteJourneyBooking::class)->handle($booking, $this->journeyAdmin());

        $this->assertSame(JourneyBookingStatus::Completed, $completed->status);
        $this->assertSame($driver->getKey(), $completed->completed_driver_id);
        $this->assertSame('1000.00', $completed->driver_compensation_earned_amount);

        // Reassigning afterwards cannot move the earning to someone who did
        // not drive it, and the frozen amount does not move either.
        $completed->forceFill(['driver_id' => $other->getKey()])->save();

        $this->assertSame($driver->getKey(), $completed->fresh()->completed_driver_id);
        $this->assertSame('1000.00', $completed->fresh()->driver_compensation_earned_amount);
    }

    public function test_a_completed_booking_cannot_be_completed_again(): void
    {
        $booking = JourneyBooking::factory()->completed()->create();

        $this->expectException(JourneyBookingException::class);

        app(CompleteJourneyBooking::class)->handle($booking, $this->journeyAdmin());
    }

    public function test_completing_without_an_agreed_compensation_is_refused(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create([
            'driver_compensation_type' => null,
            'driver_compensation_amount' => null,
        ]);

        $this->expectException(JourneyFinanceException::class);

        app(CompleteJourneyBooking::class)->handle($booking, $this->journeyAdmin());
    }

    public function test_the_free_cancellation_boundary_is_exactly_forty_eight_hours(): void
    {
        // The journey is treated as starting at the beginning of its date —
        // the earliest it could, which is the conservative reading. Time is
        // frozen at midnight so "exactly 48 hours" means exactly that.
        $this->travelTo(now()->startOfDay());

        $onTheBoundary = JourneyBooking::factory()->confirmed()->create([
            'travel_date' => now()->addDays(2)->toDateString(),
        ]);

        $this->assertTrue(
            app(CancelJourneyBooking::class)
                ->handle($onTheBoundary, $this->journeyAdmin(), 'Customer changed their plans.')
                ->cancelled_with_free_notice,
        );

        // One minute past it, and the same booking is a late cancellation.
        $justInside = JourneyBooking::factory()->confirmed()->create([
            'travel_date' => now()->addDays(2)->toDateString(),
        ]);

        $this->travelTo(now()->addMinute());

        $this->assertFalse(
            app(CancelJourneyBooking::class)
                ->handle($justInside, $this->journeyAdmin(), 'Customer changed their plans.')
                ->cancelled_with_free_notice,
        );
    }

    public function test_a_cancellation_inside_the_notice_window_is_recorded_but_charges_nothing(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create([
            'travel_date' => now()->addDay()->toDateString(),
            'tour_guide_paid_amount' => '600.00',
            'tour_guide_paid_at' => now()->subDay(),
        ]);

        $cancelled = app(CancelJourneyBooking::class)
            ->handle($booking, $this->journeyAdmin(), 'Customer could not travel.');

        $this->assertFalse($cancelled->cancelled_with_free_notice);
        // Nothing is charged, refunded or recovered automatically, and the
        // guide payment that already happened stays exactly as it was.
        $this->assertSame('600.00', $cancelled->tour_guide_paid_amount);
        $this->assertNotNull($cancelled->tour_guide_paid_at);
    }

    public function test_an_administrator_without_the_permission_cannot_confirm(): void
    {
        $booking = JourneyBooking::factory()->readyToConfirm()->create();
        $viewer = $this->adminWith('journey_bookings.view');

        $this->expectException(JourneyBookingException::class);

        app(ConfirmJourneyBooking::class)->handle($booking, $viewer);
    }
}
