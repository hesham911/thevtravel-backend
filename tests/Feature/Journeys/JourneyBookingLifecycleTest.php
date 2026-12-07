<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\OverrideJourneyBookingPrice;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\UpdateJourneyBookingSchedule;
use App\Enums\ContentStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Driver;
use App\Models\JourneyBooking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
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
        // No operation yet, so nobody is driving or guiding it: the crew
        // belongs to the departure an administrator arranges later.
        $this->assertNull($booking->journey_departure_id);
        $this->assertNull($booking->departure);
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

    /**
     * A price agreed in December is renegotiated in March often enough to be
     * ordinary work, so a confirmed booking can be adjusted — with a reason,
     * and on the record.
     *
     * The alternative the software used to leave was cancel-and-rebook,
     * which threw away the booking's history, its departure assignment and
     * every payment recorded against it in order to change one figure.
     */
    public function test_a_confirmed_booking_can_be_adjusted_on_the_record(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()->create([
            'original_price_amount' => '8000.00',
            'final_price_amount' => '8000.00',
        ]);

        $updated = app(OverrideJourneyBookingPrice::class)
            ->handle($booking, $admin, '7000.00', 'One traveller withdrew.');

        $this->assertSame('7000.00', $updated->final_price_amount);
        // The quote is never touched, so the negotiation stays legible.
        $this->assertSame('8000.00', $updated->original_price_amount);
        $this->assertSame(JourneyBookingStatus::Confirmed, $updated->status);
        $this->assertSame('One traveller withdrew.', $updated->price_override_reason);
        $this->assertSame('7000.00', $updated->outstandingCustomerAmount());

        $audit = Activity::query()->where('description', 'journey_booking.price_overridden')->latest('id')->firstOrFail();
        $this->assertTrue($audit->properties['after_confirmation']);
        $this->assertSame('confirmed', $audit->properties['status_when_agreed']);
    }

    public function test_an_adjustment_cannot_fall_below_what_the_customer_already_paid(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()->create([
            'original_price_amount' => '8000.00',
            'final_price_amount' => '8000.00',
        ]);
        app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, ['amount' => '3000.00']);

        try {
            app(OverrideJourneyBookingPrice::class)->handle($booking->fresh(), $admin, '2000.00', 'Mistyped.');
            $this->fail('A booking was priced below what the customer had paid.');
        } catch (JourneyBookingException) {
            // Expected: the booking would owe the customer a refund that
            // nothing in the system is going to pay.
            $this->assertSame('8000.00', $booking->fresh()->final_price_amount);
        }

        // Down to exactly what was paid is fine: the booking is then settled.
        $settled = app(OverrideJourneyBookingPrice::class)
            ->handle($booking->fresh(), $admin, '3000.00', 'Party reduced to the deposit.');

        $this->assertSame('3000.00', $settled->final_price_amount);
        $this->assertSame('0.00', $settled->outstandingCustomerAmount());
        $this->assertTrue($settled->isCustomerCollected());
    }

    public function test_the_agreed_price_is_locked_once_the_journey_is_performed(): void
    {
        $booking = JourneyBooking::factory()->completed()->onCompletedDeparture()->create();

        $this->expectException(JourneyBookingException::class);

        app(OverrideJourneyBookingPrice::class)->handle($booking, $this->journeyAdmin(), '1.00', 'Too late.');
    }

    public function test_the_agreed_price_is_locked_once_the_booking_is_cancelled(): void
    {
        $booking = JourneyBooking::factory()->cancelled()->create();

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

    /**
     * Confirmation is the COMMERCIAL agreement, and a price is the whole of
     * what it needs.
     *
     * It used to also demand a departure, a driver and a guide, which
     * inverted the business: a customer books in December for March, the
     * office confirms them that day, and the van and the guide are arranged
     * nearer the time once the office knows what else is going out that
     * morning. The old rule left an administrator two choices — refuse to
     * confirm a paying customer, or invent a placeholder driver and an
     * artificial departure to get past the check — and both are worse than
     * what the check was guarding against. The crew is enforced where it
     * actually matters: a departure cannot be COMPLETED without a driver and
     * an agreed fee.
     */
    public function test_confirming_needs_a_price_and_nothing_operational(): void
    {
        $admin = $this->journeyAdmin();

        // No departure, no driver, no guide — and no price either.
        $booking = JourneyBooking::factory()->create([
            'original_price_amount' => null,
            'final_price_amount' => null,
        ]);

        try {
            app(ConfirmJourneyBooking::class)->handle($booking, $admin);
            $this->fail('A booking with no agreed price was confirmed.');
        } catch (JourneyBookingException) {
            // Expected: there is no figure the company has committed to.
        }

        $priced = JourneyBooking::factory()->create(['original_price_amount' => '8000.00']);
        $confirmed = app(ConfirmJourneyBooking::class)->handle($priced, $admin);

        $this->assertSame(JourneyBookingStatus::Confirmed, $confirmed->status);
        // The quote becomes the agreed price when nobody moved it.
        $this->assertSame('8000.00', $confirmed->final_price_amount);
        // Still nothing operational, which is the ordinary case and not a gap.
        $this->assertNull($confirmed->journey_departure_id);
        // Confirming pays nobody and collects nothing.
        $this->assertFalse($confirmed->isCustomerCollected());
        $this->assertSame('8000.00', $confirmed->outstandingCustomerAmount());
    }

    public function test_an_unpriced_booking_cannot_be_confirmed_even_with_a_full_crew(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->onCrewedDeparture()->create([
            'original_price_amount' => null,
            'final_price_amount' => null,
        ]);

        $this->expectException(JourneyBookingException::class);

        app(ConfirmJourneyBooking::class)->handle($booking, $admin);
    }

    public function test_completing_the_operation_freezes_the_driver_and_what_they_earned(): void
    {
        $admin = $this->journeyAdmin();
        $driver = Driver::factory()->create();
        $other = Driver::factory()->create();
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture(transportationFee: '1000.00', driver: $driver)
            ->create(['final_price_amount' => '8000.00']);

        // ONE action: the departure and every booking that travelled on it.
        $departure = app(CompleteJourneyDeparture::class)->handle($admin, $booking->departure->fresh());
        $completedBooking = $booking->fresh();

        $this->assertSame(JourneyBookingStatus::Completed, $completedBooking->status);
        // The earning is on the operation, counted once for the day's work.
        $this->assertSame($driver->getKey(), $departure->completed_driver_id);
        $this->assertSame('1000.00', $departure->transportation_fee_earned_egp);

        // Reassigning afterwards cannot move the earning to someone who did
        // not drive it, and the frozen amount does not move either.
        $departure->forceFill(['driver_id' => $other->getKey()])->save();

        $this->assertSame($driver->getKey(), $departure->fresh()->completed_driver_id);
        $this->assertSame('1000.00', $departure->fresh()->transportation_fee_earned_egp);
    }

    /**
     * There is no standalone booking completion to repeat, so the guard that
     * matters is on the one entry point: a performed operation refuses to be
     * performed again, which is what used to let a second earning be frozen
     * for one morning's work.
     */
    public function test_a_completed_operation_cannot_be_completed_again(): void
    {
        $booking = JourneyBooking::factory()->completed()->onCompletedDeparture()->create();

        $this->expectException(JourneyDepartureException::class);

        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $booking->departure->fresh());
    }

    public function test_completing_the_operation_without_an_agreed_driver_fee_is_refused(): void
    {
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->confirmed()->onCrewedDeparture()->create();
        // A driver, but no figure anybody agreed with them.
        $booking->departure->forceFill(['agreed_transportation_fee_egp' => null])->save();

        $this->expectException(JourneyFinanceException::class);

        app(CompleteJourneyDeparture::class)->handle($admin, $booking->departure->fresh());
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
        $booking = JourneyBooking::factory()->confirmed()
            ->onCrewedDeparture(guideFee: '600.00')
            ->create(['travel_date' => now()->addDay()->toDateString()]);
        $departure = $booking->departure;
        $departure->forceFill([
            'tour_guide_paid_egp' => '600.00',
            'tour_guide_paid_at' => now()->subDay(),
        ])->save();

        $cancelled = app(CancelJourneyBooking::class)
            ->handle($booking, $this->journeyAdmin(), 'Customer could not travel.');

        $this->assertFalse($cancelled->cancelled_with_free_notice);
        // Nothing is charged, refunded or recovered automatically, and the
        // guide payment that already happened stays exactly as it was. The
        // departure may still be carrying other parties, so one booking
        // dropping out neither discharges nor recovers the day's fee.
        $this->assertSame('600.00', $departure->fresh()->tour_guide_paid_egp);
        $this->assertNotNull($departure->fresh()->tour_guide_paid_at);
    }

    public function test_an_administrator_without_the_permission_cannot_confirm(): void
    {
        $booking = JourneyBooking::factory()->readyToConfirm()->create();
        $viewer = $this->adminWith('journey_bookings.view');

        $this->expectException(JourneyBookingException::class);

        app(ConfirmJourneyBooking::class)->handle($booking, $viewer);
    }
}
