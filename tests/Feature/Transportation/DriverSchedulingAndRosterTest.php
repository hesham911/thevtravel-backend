<?php

namespace Tests\Feature\Transportation;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\Transportation\TripType;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Support\Transportation\DriverSchedulingContext;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The roster rules: who may be assigned, what the dispatcher is warned
 * about, and which drivers may never be deleted.
 */
class DriverSchedulingAndRosterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
        Carbon::setTestNow(Carbon::parse('2027-03-01 08:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** @param  array<int, string>  $permissions */
    private function adminWith(array $permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
        ]);

        if ($permissions !== []) {
            $admin->givePermissionTo($permissions);
        }

        return $admin;
    }

    // ── Assignability ──────────────────────────────────────────────────────

    public function test_an_active_driver_is_assignable_and_an_inactive_one_is_not(): void
    {
        $this->assertTrue(Driver::factory()->create()->isAssignable());
        $this->assertFalse(Driver::factory()->inactive()->create()->isAssignable());
    }

    public function test_capacity_is_measured_against_everyone_who_needs_a_seat(): void
    {
        $driver = Driver::factory()->seating(4)->create();
        $booking = TransportationBooking::factory()->create([
            'adults_count' => 2,
            'children_count' => 1,
            'young_children_count' => 1,
        ]);

        $this->assertSame(4, $booking->total_passengers);
        $this->assertTrue($driver->canCarry($booking->total_passengers));
        $this->assertFalse(Driver::factory()->seating(3)->create()->canCarry($booking->total_passengers));
    }

    // ── Scheduling context ─────────────────────────────────────────────────

    public function test_nearby_assignments_around_the_requested_pickup_are_listed(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->create([
            'pickup_at' => '2027-03-10 12:00:00',
        ]);

        $nearby = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create([
            'pickup_at' => '2027-03-10 15:00:00',
        ]);
        $farAway = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create([
            'pickup_at' => '2027-03-12 12:00:00',
        ]);

        $context = DriverSchedulingContext::for($driver, $booking);

        $this->assertTrue($context->nearbyBookings->contains($nearby));
        $this->assertFalse($context->nearbyBookings->contains($farAway));
    }

    public function test_an_overlapping_trip_is_flagged_as_a_possible_conflict(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->create([
            'pickup_at' => '2027-03-10 12:00:00',
        ]);
        $clash = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create([
            'pickup_at' => '2027-03-10 12:00:00',
        ]);

        $context = DriverSchedulingContext::for($driver, $booking);

        $this->assertTrue($context->overlappingBookings->contains($clash));
        $this->assertTrue($context->hasWarnings());
    }

    public function test_the_waiting_window_is_part_of_the_conflict_check(): void
    {
        $driver = Driver::factory()->create();
        // A wait-and-return job occupies the car for three hours, so a trip
        // starting two hours later clashes even though the pickup times do not.
        $booking = TransportationBooking::factory()->confirmed()->waiting(180)->create([
            'pickup_at' => '2027-03-10 12:00:00',
            'return_at' => null,
        ]);
        $later = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create([
            'pickup_at' => '2027-03-10 14:00:00',
        ]);

        $context = DriverSchedulingContext::for($driver, $booking);

        $this->assertTrue($context->overlappingBookings->contains($later));
    }

    public function test_the_return_leg_is_part_of_the_conflict_check(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->create([
            'pickup_at' => '2027-03-10 09:00:00',
            'trip_type' => TripType::Return,
            'return_at' => '2027-03-10 19:00:00',
        ]);
        $midday = TransportationBooking::factory()->confirmed()->assignedTo($driver)->create([
            'pickup_at' => '2027-03-10 13:00:00',
        ]);

        $context = DriverSchedulingContext::for($driver, $booking);

        $this->assertTrue($context->overlappingBookings->contains($midday));
    }

    public function test_a_capacity_shortfall_produces_a_warning_but_never_blocks(): void
    {
        $driver = Driver::factory()->seating(3)->create();
        $booking = TransportationBooking::factory()->confirmed()->create([
            'adults_count' => 6,
            'children_count' => 0,
            'young_children_count' => 0,
            'luggage_count' => 1,
        ]);

        $context = DriverSchedulingContext::for($driver, $booking);

        $this->assertFalse($context->hasEnoughSeats);
        $this->assertTrue($context->hasWarnings());
        $this->assertNotEmpty($context->warnings());
    }

    public function test_a_completed_or_cancelled_trip_is_not_counted_as_a_conflict(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed()->create([
            'pickup_at' => '2027-03-10 12:00:00',
        ]);
        TransportationBooking::factory()->completed($driver)->create(['pickup_at' => '2027-03-10 12:00:00']);
        TransportationBooking::factory()->cancelled()->assignedTo($driver)->create(['pickup_at' => '2027-03-10 12:00:00']);

        $context = DriverSchedulingContext::for($driver, $booking);

        $this->assertTrue($context->nearbyBookings->isEmpty());
    }

    // ── Driver lists on the details page ───────────────────────────────────

    public function test_upcoming_and_previous_trips_are_split_by_the_pickup_time(): void
    {
        $driver = Driver::factory()->create();
        $past = TransportationBooking::factory()->assignedTo($driver)->create(['pickup_at' => '2027-02-20 10:00:00']);
        $future = TransportationBooking::factory()->assignedTo($driver)->create(['pickup_at' => '2027-03-20 10:00:00']);

        $this->assertTrue($driver->upcomingBookings()->get()->contains($future));
        $this->assertFalse($driver->upcomingBookings()->get()->contains($past));
        $this->assertTrue($driver->previousBookings()->get()->contains($past));
        $this->assertFalse($driver->previousBookings()->get()->contains($future));
    }

    // ── Deletion is refused for a driver with history ─────────────────────

    public function test_a_driver_with_no_bookings_can_be_deleted(): void
    {
        $admin = $this->adminWith(['drivers.view', 'drivers.delete']);
        $driver = Driver::factory()->create();

        $this->assertTrue($admin->can('delete', $driver));
    }

    public function test_a_driver_with_bookings_cannot_be_deleted(): void
    {
        $admin = $this->adminWith(['drivers.view', 'drivers.delete']);
        $driver = Driver::factory()->create();
        TransportationBooking::factory()->assignedTo($driver)->create();

        $this->assertFalse($admin->can('delete', $driver->fresh()));
        $this->assertFalse($admin->can('forceDelete', $driver->fresh()));
    }

    public function test_a_driver_who_only_completed_a_trip_cannot_be_deleted(): void
    {
        $admin = $this->adminWith(['drivers.view', 'drivers.delete']);
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->completed($driver)->create();
        // The current driver is moved away; the completed driver stays.
        $booking->forceFill(['driver_id' => null])->save();

        $this->assertTrue($driver->fresh()->hasBookingHistory());
        $this->assertFalse($admin->can('delete', $driver->fresh()));
    }

    public function test_bulk_deletion_of_drivers_is_refused_outright(): void
    {
        $admin = $this->adminWith(['drivers.view', 'drivers.delete']);

        $this->assertFalse($admin->can('deleteAny', Driver::class));
        $this->assertFalse($admin->can('forceDeleteAny', Driver::class));
    }

    public function test_deactivating_a_driver_leaves_their_history_untouched(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->completed($driver)->create();

        $driver->update(['is_active' => false]);

        $this->assertSame($driver->getKey(), $booking->fresh()->completed_driver_id);
        $this->assertTrue($driver->fresh()->completedBookings()->exists());
    }
}
