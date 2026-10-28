<?php

namespace Tests\Feature\Transportation;

use App\Actions\Transportation\AssignDriverToBooking;
use App\Actions\Transportation\CancelTransportationBooking;
use App\Actions\Transportation\CompleteTransportationBooking;
use App\Actions\Transportation\ConfirmTransportationBooking;
use App\Actions\Transportation\MoveTransportationBookingIntoReview;
use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationBookingAssignment;
use App\Models\TransportationSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The booking lifecycle and driver assignment as the domain actions enforce
 * them — the rules that have to hold however they are called, not only
 * through the dashboard.
 */
class TransportationBookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Completion snapshots the driver's commission from the global rate
        // and refuses to run while none is configured, so the lifecycle
        // tests need one set. What the rate is does not matter here — the
        // commission rules themselves are covered by
        // TransportationCommissionTest.
        TransportationSetting::current()
            ->forceFill(['driver_commission_percentage' => '10.00'])
            ->save();
    }

    private function admin(): Admin
    {
        return Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
        ]);
    }

    private function review(TransportationBooking $booking, ?Admin $admin = null): TransportationBooking
    {
        return app(MoveTransportationBookingIntoReview::class)->handle($booking, $admin ?? $this->admin());
    }

    /** @param  array<string, mixed>  $overrides */
    private function confirm(TransportationBooking $booking, array $overrides = [], ?Admin $admin = null): TransportationBooking
    {
        return app(ConfirmTransportationBooking::class)->handle(
            $booking,
            $admin ?? $this->admin(),
            array_merge([
                'price_usd' => 55.00,
                'pickup_at' => $booking->pickup_at->toDateTimeString(),
                'return_at' => $booking->return_at?->toDateTimeString(),
            ], $overrides),
        );
    }

    private function assign(TransportationBooking $booking, ?Driver $driver, ?Admin $admin = null): TransportationBooking
    {
        return app(AssignDriverToBooking::class)->handle($booking, $driver, $admin ?? $this->admin());
    }

    private function complete(TransportationBooking $booking, ?Admin $admin = null): TransportationBooking
    {
        return app(CompleteTransportationBooking::class)->handle($booking, $admin ?? $this->admin());
    }

    private function cancel(TransportationBooking $booking, string $reason = 'Customer cancelled.', ?Admin $admin = null): TransportationBooking
    {
        return app(CancelTransportationBooking::class)->handle($booking, $admin ?? $this->admin(), $reason);
    }

    // ── Review ─────────────────────────────────────────────────────────────

    public function test_a_pending_request_can_be_taken_into_review(): void
    {
        $admin = $this->admin();
        $booking = TransportationBooking::factory()->create();

        $this->review($booking, $admin);

        $this->assertSame(TransportationBookingStatus::InReview, $booking->fresh()->status);
        $this->assertNotNull($booking->fresh()->in_review_at);
        $this->assertSame($admin->getKey(), $booking->fresh()->reviewed_by_admin_id);
    }

    public function test_a_confirmed_booking_cannot_be_taken_back_into_review(): void
    {
        $booking = TransportationBooking::factory()->confirmed()->create();

        $this->expectException(TransportationBookingException::class);

        $this->review($booking);
    }

    // ── Confirmation ───────────────────────────────────────────────────────

    public function test_confirmation_records_the_agreed_price_and_the_final_pickup_time(): void
    {
        $admin = $this->admin();
        $booking = TransportationBooking::factory()->inReview()->create();
        $agreedPickup = $booking->pickup_at->copy()->addHour();

        $this->confirm($booking, [
            'price_usd' => 72.50,
            'pickup_at' => $agreedPickup->toDateTimeString(),
        ], $admin);

        $booking->refresh();

        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->status);
        $this->assertSame('72.50', $booking->confirmed_price_usd);
        $this->assertSame('USD', $booking->price_currency);
        $this->assertSame($agreedPickup->toDateTimeString(), $booking->pickup_at->toDateTimeString());
        $this->assertSame($admin->getKey(), $booking->confirmed_by_admin_id);
        $this->assertNotNull($booking->confirmed_at);
    }

    public function test_a_pending_request_can_be_confirmed_without_passing_through_review(): void
    {
        $booking = TransportationBooking::factory()->create();

        $this->confirm($booking);

        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->fresh()->status);
    }

    public function test_confirmation_without_a_positive_price_is_refused(): void
    {
        $booking = TransportationBooking::factory()->create();

        $this->expectException(TransportationBookingException::class);

        $this->confirm($booking, ['price_usd' => 0]);
    }

    public function test_confirmation_does_not_require_or_assign_a_driver(): void
    {
        $booking = TransportationBooking::factory()->create();

        $this->confirm($booking);

        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->fresh()->status);
        $this->assertNull($booking->fresh()->driver_id);
    }

    public function test_confirming_a_return_trip_keeps_a_return_time(): void
    {
        $booking = TransportationBooking::factory()->returnTrip()->create();
        $agreedReturn = $booking->return_at->copy()->addHour();

        $this->confirm($booking, ['return_at' => $agreedReturn->toDateTimeString()]);

        $this->assertSame($agreedReturn->toDateTimeString(), $booking->fresh()->return_at->toDateTimeString());
    }

    public function test_confirming_a_return_trip_with_no_return_time_anywhere_is_refused(): void
    {
        // A return trip whose guest-supplied return time has been cleared:
        // confirmation must refuse rather than invent a time.
        $booking = TransportationBooking::factory()->returnTrip()->create();
        $booking->forceFill(['return_at' => null])->save();

        $this->expectException(TransportationBookingException::class);

        try {
            $this->confirm($booking->fresh(), ['return_at' => null]);
        } finally {
            $this->assertSame(TransportationBookingStatus::Pending, $booking->fresh()->status);
            $this->assertNull($booking->fresh()->return_at);
        }
    }

    public function test_confirming_a_return_trip_with_a_return_before_the_pickup_is_refused(): void
    {
        $booking = TransportationBooking::factory()->returnTrip()->create();

        $this->expectException(TransportationBookingException::class);

        try {
            $this->confirm($booking, [
                'pickup_at' => $booking->pickup_at->toDateTimeString(),
                'return_at' => $booking->pickup_at->copy()->subHour()->toDateTimeString(),
            ]);
        } finally {
            $this->assertSame(TransportationBookingStatus::Pending, $booking->fresh()->status);
        }
    }

    public function test_confirmation_can_clear_an_existing_administrative_note(): void
    {
        $booking = TransportationBooking::factory()->create();
        $booking->forceFill(['admin_notes' => 'Old note.'])->save();

        $this->confirm($booking->fresh(), ['admin_notes' => null]);

        $this->assertNull($booking->fresh()->admin_notes);
    }

    public function test_confirmation_keeps_an_existing_note_when_none_is_submitted(): void
    {
        $booking = TransportationBooking::factory()->create();
        $booking->forceFill(['admin_notes' => 'Keep me.'])->save();

        // No admin_notes key at all — a caller that does not deal in notes.
        $this->confirm($booking->fresh());

        $this->assertSame('Keep me.', $booking->fresh()->admin_notes);
    }

    // ── Assignment ─────────────────────────────────────────────────────────

    public function test_a_driver_can_be_assigned_to_a_confirmed_booking(): void
    {
        $booking = TransportationBooking::factory()->confirmed()->create();
        $driver = Driver::factory()->create();

        $this->assign($booking, $driver);

        $this->assertSame($driver->getKey(), $booking->fresh()->driver_id);
    }

    public function test_an_inactive_driver_cannot_be_assigned(): void
    {
        $booking = TransportationBooking::factory()->confirmed()->create();
        $inactive = Driver::factory()->inactive()->create();

        $this->expectException(TransportationBookingException::class);

        try {
            $this->assign($booking, $inactive);
        } finally {
            $this->assertNull($booking->fresh()->driver_id);
        }
    }

    public function test_a_first_assignment_is_recorded_in_history(): void
    {
        $admin = $this->admin();
        $booking = TransportationBooking::factory()->confirmed()->create();
        $driver = Driver::factory()->create();

        $this->assign($booking, $driver, $admin);

        $assignment = TransportationBookingAssignment::sole();

        $this->assertSame($booking->getKey(), $assignment->transportation_booking_id);
        $this->assertNull($assignment->previous_driver_id);
        $this->assertSame($driver->getKey(), $assignment->new_driver_id);
        $this->assertSame($admin->getKey(), $assignment->assigned_by_admin_id);
    }

    public function test_reassignment_preserves_the_previous_driver_the_new_driver_and_the_administrator(): void
    {
        $firstAdmin = $this->admin();
        $secondAdmin = $this->admin();
        $booking = TransportationBooking::factory()->confirmed()->create();
        $first = Driver::factory()->create();
        $second = Driver::factory()->create();

        $this->assign($booking, $first, $firstAdmin);
        $this->assign($booking->fresh(), $second, $secondAdmin);

        $history = $booking->fresh()->assignments;

        $this->assertCount(2, $history);
        $this->assertNull($history[0]->previous_driver_id);
        $this->assertSame($first->getKey(), $history[0]->new_driver_id);
        $this->assertSame($firstAdmin->getKey(), $history[0]->assigned_by_admin_id);
        $this->assertSame($first->getKey(), $history[1]->previous_driver_id);
        $this->assertSame($second->getKey(), $history[1]->new_driver_id);
        $this->assertSame($secondAdmin->getKey(), $history[1]->assigned_by_admin_id);
        $this->assertNotNull($history[1]->created_at);
    }

    public function test_a_driver_can_be_assigned_before_the_booking_is_confirmed(): void
    {
        $booking = TransportationBooking::factory()->create();
        $driver = Driver::factory()->create();

        $this->assign($booking, $driver);

        $this->assertSame($driver->getKey(), $booking->fresh()->driver_id);
        $this->assertSame(TransportationBookingStatus::Pending, $booking->fresh()->status);
    }

    public function test_a_completed_booking_cannot_be_reassigned(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->completed($driver)->create();
        $other = Driver::factory()->create();

        $this->expectException(TransportationBookingException::class);

        try {
            $this->assign($booking, $other);
        } finally {
            $this->assertSame($driver->getKey(), $booking->fresh()->driver_id);
        }
    }

    public function test_a_cancelled_booking_cannot_be_reassigned(): void
    {
        $booking = TransportationBooking::factory()->cancelled()->create();

        $this->expectException(TransportationBookingException::class);

        $this->assign($booking, Driver::factory()->create());
    }

    public function test_insufficient_capacity_does_not_block_an_assignment(): void
    {
        $booking = TransportationBooking::factory()->confirmed()->create([
            'adults_count' => 6,
            'children_count' => 0,
            'young_children_count' => 0,
        ]);
        $smallCar = Driver::factory()->seating(3)->create();

        $this->assign($booking, $smallCar);

        $this->assertSame($smallCar->getKey(), $booking->fresh()->driver_id);
    }

    // ── Completion ─────────────────────────────────────────────────────────

    public function test_completion_requires_an_assigned_driver(): void
    {
        $booking = TransportationBooking::factory()->confirmed()->create();

        $this->expectException(TransportationBookingException::class);

        try {
            $this->complete($booking);
        } finally {
            $this->assertSame(TransportationBookingStatus::Confirmed, $booking->fresh()->status);
        }
    }

    public function test_completion_requires_the_assigned_driver_to_still_be_active(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create();
        $driver->update(['is_active' => false]);

        $this->expectException(TransportationBookingException::class);

        $this->complete($booking->fresh());
    }

    public function test_completion_freezes_the_driver_who_ran_the_trip(): void
    {
        $admin = $this->admin();
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create();

        $this->complete($booking, $admin);

        $booking->refresh();

        $this->assertSame(TransportationBookingStatus::Completed, $booking->status);
        $this->assertSame($driver->getKey(), $booking->completed_driver_id);
        $this->assertNotNull($booking->completed_at);
        $this->assertSame($admin->getKey(), $booking->completed_by_admin_id);
    }

    public function test_a_pending_booking_cannot_be_completed(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->assignedTo($driver)->create();

        $this->expectException(TransportationBookingException::class);

        $this->complete($booking);
    }

    public function test_completion_snapshots_the_commission_but_records_no_payment(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed(200.00)->assignedTo($driver)->create();

        $this->complete($booking);

        $booking->refresh();

        // The earning is frozen onto the trip at completion, from the rate in
        // force at that moment.
        $this->assertSame('10.00', $booking->driver_commission_percentage);
        $this->assertSame('20.00', $booking->driver_commission_amount_usd);

        // What completion still does NOT record is that the customer paid.
        // That is a collection, a separate event with its own table — a
        // completed trip is not evidence of money changing hands.
        $this->assertFalse($booking->hasRecordedCollection());
        $this->assertTrue($booking->isAwaitingCollectionRecord());
    }

    // ── Cancellation ───────────────────────────────────────────────────────

    public function test_a_booking_can_be_cancelled_with_a_reason(): void
    {
        $admin = $this->admin();
        $booking = TransportationBooking::factory()->confirmed()->create();

        $this->cancel($booking, 'Flight was rescheduled.', $admin);

        $booking->refresh();

        $this->assertSame(TransportationBookingStatus::Cancelled, $booking->status);
        $this->assertSame('Flight was rescheduled.', $booking->cancellation_reason);
        $this->assertNotNull($booking->cancelled_at);
        $this->assertSame($admin->getKey(), $booking->cancelled_by_admin_id);
    }

    public function test_cancellation_records_no_fee_and_no_commission(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create();

        $this->cancel($booking);

        $booking->refresh();

        $this->assertNull($booking->completed_driver_id);
        $this->assertNull($booking->driver_commission_percentage);
        $this->assertNull($booking->driver_commission_amount_usd);
    }

    public function test_a_completed_booking_cannot_be_cancelled(): void
    {
        $booking = TransportationBooking::factory()->completed()->create();

        $this->expectException(TransportationBookingException::class);

        $this->cancel($booking);
    }

    public function test_a_cancelled_booking_cannot_be_confirmed_again(): void
    {
        $booking = TransportationBooking::factory()->cancelled()->create();

        $this->expectException(TransportationBookingException::class);

        $this->confirm($booking);
    }

    // ── The trail ──────────────────────────────────────────────────────────

    public function test_every_lifecycle_move_is_written_to_the_activity_log(): void
    {
        $admin = $this->admin();
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->create();

        $this->review($booking, $admin);
        $this->confirm($booking->fresh(), [], $admin);
        $this->assign($booking->fresh(), $driver, $admin);
        $this->complete($booking->fresh(), $admin);

        $descriptions = Activity::query()
            ->where('log_name', 'transportation')
            ->orderBy('id')
            ->pluck('description')
            ->all();

        $this->assertSame([
            'transportation_booking.in_review',
            'transportation_booking.confirmed',
            'transportation_booking.driver_assigned',
            'transportation_booking.completed',
        ], $descriptions);

        $this->assertSame($admin->getKey(), Activity::query()->latest('id')->first()->causer_id);
    }

    public function test_a_reassignment_is_logged_separately_from_a_first_assignment(): void
    {
        $booking = TransportationBooking::factory()->confirmed()->create();

        $this->assign($booking, Driver::factory()->create());
        $this->assign($booking->fresh(), Driver::factory()->create());

        $this->assertSame(
            ['transportation_booking.driver_assigned', 'transportation_booking.driver_reassigned'],
            Activity::query()->where('log_name', 'transportation')->orderBy('id')->pluck('description')->all(),
        );
    }
}
