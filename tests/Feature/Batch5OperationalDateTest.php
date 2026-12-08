<?php

namespace Tests\Feature;

use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\UpdateJourneyBookingSchedule;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Widgets\OperationalOverview;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyOperationalQueries;
use App\Support\Journeys\JourneyBusinessDate;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class Batch5OperationalDateTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->journeyAdmin(), 'admin');
        $this->travelTo(Carbon::parse('2026-12-07 22:30:00', 'UTC'));
    }

    public function test_today_and_next_two_days_use_cairo_calendar_while_event_timezone_remains_utc(): void
    {
        $previous = JourneyDeparture::factory()->on('2026-12-07')->create();
        $today = JourneyDeparture::factory()->on('2026-12-08')->create();
        $tomorrow = JourneyDeparture::factory()->on('2026-12-09')->create();
        $future = JourneyDeparture::factory()->on('2026-12-10')->create();
        $this->assertSame([$today->id], JourneyOperationalQueries::today(JourneyDeparture::query())->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$today->id, $tomorrow->id], JourneyOperationalQueries::nextTwoDays(JourneyDeparture::query())->pluck('id')->all());
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('2026-12-07', now()->toDateString());
    }

    public function test_public_quote_rejects_yesterdays_cairo_travel_date_near_midnight(): void
    {
        $journey = $this->publishedJourney();
        $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', [
            'travel_date' => '2026-12-07', 'booking_type' => 'private', 'adults_count' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('travel_date');
        $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', [
            'travel_date' => '2026-12-08', 'booking_type' => 'private', 'adults_count' => 2,
        ])->assertOk();
    }

    public function test_departure_creation_refuses_previous_cairo_day_even_while_utc_still_has_that_date(): void
    {
        $journey = $this->publishedJourney();
        $this->expectException(JourneyDepartureException::class);
        app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, '2026-12-07');
    }

    public function test_current_cairo_departure_can_complete_and_keeps_utc_execution_timestamp(): void
    {
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->on('2026-12-08')->crewed('8500', '1200')->create();
        $booking = JourneyBooking::factory()->for($journey)->travellingOn('2026-12-08')->create([
            'journey_departure_id' => $departure->id, 'status' => 'confirmed', 'booking_type' => 'group',
            'adults_count' => 4, 'final_price_amount' => '600',
        ]);
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure);
        $this->assertSame('completed', $departure->fresh()->status->value);
        $this->assertSame('completed', $booking->fresh()->status->value);
        $this->assertSame('2026-12-07 22:30:00', $departure->fresh()->completed_at->format('Y-m-d H:i:s'));
    }

    public function test_tomorrows_cairo_departure_cannot_complete(): void
    {
        $departure = JourneyDeparture::factory()->on('2026-12-09')->crewed()->create();
        $this->expectException(JourneyDepartureException::class);
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure);
    }

    public function test_upcoming_and_overdue_lists_share_the_cairo_date(): void
    {
        $past = JourneyDeparture::factory()->on('2026-12-07')->create();
        $today = JourneyDeparture::factory()->on('2026-12-08')->create();
        $this->assertSame([$today->id], JourneyDeparture::query()->upcoming()->pluck('id')->all());
        $this->assertSame([$today->id], JourneyOperationalQueries::upcoming(JourneyDeparture::query())->pluck('id')->all());
        $overdue = JourneyBooking::factory()->confirmed()->travellingOn('2026-12-07')->create(['booking_type' => 'private', 'adults_count' => 2]);
        $current = JourneyBooking::factory()->confirmed()->travellingOn('2026-12-08')->create(['booking_type' => 'private', 'adults_count' => 2]);
        $this->assertSame([$current->id], JourneyBooking::query()->upcoming()->pluck('id')->all());
        Livewire::test(ListJourneyBookings::class)
            ->filterTable('overdue_unassigned')->assertCanSeeTableRecords([$overdue])->assertCanNotSeeTableRecords([$current]);
        Livewire::test(OperationalOverview::class)
            ->assertSee('8 December 2026')->assertDontSee('7 December 2026');
    }

    public function test_public_booking_refuses_previous_cairo_date_and_accepts_current_day(): void
    {
        $journey = $this->publishedJourney();
        $data = ['journey_id' => $journey->id, 'travel_date' => '2026-12-07', 'booking_type' => 'private', 'adults_count' => 2,
            'full_name' => 'TEST ONLY Cairo midnight', 'phone_country_code' => '+20', 'phone_number' => '1012345678'];
        $this->postJson('/api/public/journey-bookings', $data)->assertUnprocessable()->assertJsonValidationErrors('travel_date');
        $data['travel_date'] = '2026-12-08';
        $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $data)->assertOk();
        $this->postJson('/api/public/journey-bookings', [...$data, 'quote_token' => $quote->json('data.quote_token')])->assertCreated();
    }

    public function test_schedule_change_uses_calendar_dates_without_rewriting_the_original_request(): void
    {
        $booking = JourneyBooking::factory()->travellingOn('2026-12-09')->create();
        app(UpdateJourneyBookingSchedule::class)->handle($booking, $this->journeyAdmin(), '2026-12-08');
        $this->assertSame('2026-12-08', $booking->fresh()->travel_date->toDateString());
        $this->assertSame('2026-12-09', $booking->fresh()->requested_travel_date->toDateString());
        $this->expectException(JourneyBookingException::class);
        app(UpdateJourneyBookingSchedule::class)->handle($booking->fresh(), $this->journeyAdmin(), '2026-12-07');
    }

    public function test_guide_upcoming_departures_follow_the_same_cairo_calendar(): void
    {
        $guide = TourGuide::factory()->create();
        JourneyDeparture::factory()->on('2026-12-07')->create(['tour_guide_id' => $guide->id]);
        $today = JourneyDeparture::factory()->on('2026-12-08')->create(['tour_guide_id' => $guide->id]);
        $this->assertSame([$today->id], $guide->upcomingJourneyDepartures()->pluck('id')->all());
    }

    #[TestWith(['2026-12-07 21:59:59', '2026-12-07'])]
    #[TestWith(['2026-12-07 22:00:00', '2026-12-08'])]
    #[TestWith(['2026-07-01 20:59:59', '2026-07-01'])]
    #[TestWith(['2026-07-01 21:00:00', '2026-07-02'])]
    public function test_operational_calendar_uses_iana_daylight_saving_boundaries(string $utc, string $expected): void
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
        $this->assertSame($expected, JourneyBusinessDate::today()->toDateString());
        $this->assertSame('UTC', config('app.timezone'));
    }
}
