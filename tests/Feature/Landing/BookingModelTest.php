<?php

namespace Tests\Feature\Landing;

use App\Enums\BookingStatus;
use App\Models\Booking;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BookingModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_factory_creates_valid_booking(): void
    {
        $booking = Booking::factory()->create();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id]);
        $this->assertSame(BookingStatus::Pending, $booking->status);
    }

    public function test_status_is_cast_to_enum(): void
    {
        $booking = Booking::factory()->confirmed()->create();

        $this->assertInstanceOf(BookingStatus::class, $booking->fresh()->status);
        $this->assertSame(BookingStatus::Confirmed, $booking->fresh()->status);
    }

    public function test_scheduled_at_is_cast_to_datetime(): void
    {
        $booking = Booking::factory()->create();

        $this->assertInstanceOf(Carbon::class, $booking->fresh()->scheduled_at);
    }

    public function test_scheduled_at_must_be_unique(): void
    {
        $slot = now()->addDay();
        Booking::factory()->create(['scheduled_at' => $slot]);

        $this->expectException(UniqueConstraintViolationException::class);

        Booking::factory()->create(['scheduled_at' => $slot]);
    }

    public function test_upcoming_scope_excludes_past_bookings(): void
    {
        Booking::factory()->create(['scheduled_at' => now()->addDay()]);
        Booking::factory()->create(['scheduled_at' => now()->subDay()]);

        $this->assertSame(1, Booking::upcoming()->count());
    }

    public function test_soft_deletes_are_supported(): void
    {
        $booking = Booking::factory()->create();

        $booking->delete();

        $this->assertSoftDeleted('bookings', ['id' => $booking->id]);
    }
}
