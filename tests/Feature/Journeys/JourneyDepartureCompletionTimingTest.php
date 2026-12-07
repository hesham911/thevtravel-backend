<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * An operation cannot be completed before it has taken place.
 *
 * Completion is the one act that freezes the driver's earning, the reporting
 * exchange rate and the budget, and completes every customer's service — and
 * all of it is deliberately immutable afterwards. Performing it on a
 * departure still in the future recognises transportation earnings and
 * customer service that have not happened, in a form that cannot be
 * corrected. The usability database held exactly that: a departure dated
 * seven weeks ahead, completed, with the driver's fee already frozen.
 *
 * Measured in whole days, because a departure carries a date and not a time.
 * The van that goes out this morning is completed this evening, and refusing
 * that would need a time of day the business does not record. Tomorrow's
 * departure is refused; today's is not.
 *
 * Nothing here invents a cancellation, rescheduling or early-completion
 * policy. A departure that genuinely needs closing before its date is an
 * owner decision with no agreed treatment, so the guard refuses and says
 * when the departure is.
 */
class JourneyDepartureCompletionTimingTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    /** A departure ready to be completed in every respect but its date. */
    private function departureOn(string $date): JourneyDeparture
    {
        $journey = $this->publishedJourney();

        $departure = JourneyDeparture::factory()->for($journey)->create([
            'driver_id' => Driver::factory()->create()->id,
            'agreed_transportation_fee_egp' => '4000.00',
            'departure_date' => $date,
        ]);

        JourneyBooking::factory()->for($journey)->confirmed()
            ->travellingOn($date)
            ->create(['journey_departure_id' => $departure->id]);

        return $departure->fresh();
    }

    public function test_a_future_dated_departure_cannot_be_completed(): void
    {
        $this->seedPermissions();
        $departure = $this->departureOn(today()->addDays(30)->toDateString());

        try {
            app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure);
            $this->fail('A departure thirty days away was completed.');
        } catch (JourneyDepartureException $exception) {
            $this->assertSame(
                __('admin.journey_departures.error_completion_before_departure', [
                    'date' => $departure->departure_date->toFormattedDateString(),
                ]),
                $exception->getMessage(),
            );
        }
    }

    /**
     * And nothing at all is written: no earning frozen, no customer's
     * service completed, no rate fixed.
     */
    public function test_a_refused_completion_recognises_nothing(): void
    {
        $this->seedPermissions();
        $departure = $this->departureOn(today()->addDay()->toDateString());

        try {
            app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure);
        } catch (JourneyDepartureException) {
            // Asserted below.
        }

        $fresh = $departure->fresh();

        $this->assertNotSame(JourneyDepartureStatus::Completed, $fresh->status);
        $this->assertNull($fresh->transportation_fee_earned_egp);
        $this->assertNull($fresh->completed_driver_id);
        $this->assertNull($fresh->completed_at);
        $this->assertNull($fresh->estimate_snapshot);

        foreach ($fresh->bookings as $booking) {
            $this->assertNotSame(JourneyBookingStatus::Completed, $booking->status);
        }
    }

    /** The van that went out this morning is completed this evening. */
    public function test_a_departure_scheduled_for_today_can_be_completed(): void
    {
        $this->seedPermissions();
        $departure = $this->departureOn(today()->toDateString());

        $completed = app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure);

        $this->assertSame(JourneyDepartureStatus::Completed, $completed->status);
        $this->assertSame('4000.00', $completed->transportation_fee_earned_egp);
    }

    /** As is one that ran last week and is being caught up on. */
    public function test_a_past_departure_can_be_completed(): void
    {
        $this->seedPermissions();
        $departure = $this->departureOn(today()->subWeek()->toDateString());

        $completed = app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure);

        $this->assertSame(JourneyDepartureStatus::Completed, $completed->status);
    }

    /**
     * The guard is in the action, so it holds whatever reached it — a
     * crafted Livewire request included, which is why hiding the button
     * would not have been enough.
     */
    public function test_the_guard_is_not_a_property_of_the_button(): void
    {
        $this->seedPermissions();
        $journey = Journey::factory()->create();

        $departure = JourneyDeparture::factory()->for($journey)->create([
            'driver_id' => Driver::factory()->create()->id,
            'agreed_transportation_fee_egp' => '4000.00',
            'departure_date' => today()->addDays(2)->toDateString(),
        ]);

        $this->expectException(JourneyDepartureException::class);

        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure);
    }
}
