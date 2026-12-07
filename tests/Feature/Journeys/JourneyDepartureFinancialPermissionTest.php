<?php

namespace Tests\Feature\Journeys;

use App\Enums\Journeys\JourneyBookingType;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyDepartureFinancialPermissionTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_a_dispatcher_can_assign_without_seeing_financial_projections(): void
    {
        [$departure, $booking] = $this->departureAndBooking();
        $this->actingAs($this->adminWith('journey_departures.view', 'journey_departures.assign'), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertOk()
            ->mountAction('assignBookingsToDeparture')
            ->setActionData(['booking_ids' => [$booking->getKey()]])
            ->assertMountedActionModalDontSee('$120.00')
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame($departure->getKey(), $booking->fresh()->journey_departure_id);
    }

    public function test_financial_readers_can_see_the_merge_profit_projection(): void
    {
        [$departure, $booking] = $this->departureAndBooking();
        $this->actingAs($this->adminWith('journey_departures.view', 'journey_departures.assign', 'journey_bookings.view_financials'), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertOk()
            ->mountAction('assignBookingsToDeparture')
            ->setActionData(['booking_ids' => [$booking->getKey()]])
            ->assertMountedActionModalSee('$120.00');
    }

    /**
     * The two acts that move money out of the company are their own
     * permissions, held by nobody who was not given them.
     *
     * A dispatcher arranges vans. Recording what the day really cost, and
     * recording that a driver was paid, are finance work: an administrator
     * who can plan a departure must not be able to assert that money left
     * the company, because an unchallenged payment record is how a payment
     * that never happened becomes history.
     */
    public function test_recording_expenses_and_paying_the_driver_need_their_own_permissions(): void
    {
        [$departure] = $this->departureAndBooking();
        $dispatcher = $this->adminWith('journey_departures.view', 'journey_departures.assign');
        $this->actingAs($dispatcher, 'admin');

        $this->assertFalse($dispatcher->can('recordExpenses', $departure));
        $this->assertFalse($dispatcher->can('payDriver', $departure));

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertOk()
            ->assertActionHidden('recordDepartureCosts')
            ->assertActionHidden('payTransportationFee');
    }

    public function test_the_two_finance_permissions_are_granted_independently(): void
    {
        [$departure] = $this->departureAndBooking();

        $recorder = $this->adminWith('journey_departures.view', 'journey_departures.record_expenses');
        $this->assertTrue($recorder->can('recordExpenses', $departure));
        // Recording a cost is not the same authority as paying somebody.
        $this->assertFalse($recorder->can('payDriver', $departure));

        $payer = $this->adminWith('journey_departures.view', 'journey_bookings.pay_driver');
        $this->assertTrue($payer->can('payDriver', $departure));
        $this->assertFalse($payer->can('recordExpenses', $departure));

        $this->actingAs($recorder, 'admin');
        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertOk()
            ->assertActionVisible('recordDepartureCosts')
            ->assertActionHidden('payTransportationFee');
    }

    /** @return array{JourneyDeparture, JourneyBooking} */
    private function departureAndBooking(): array
    {
        $journey = $this->publishedJourney();
        $date = now()->addDays(14)->toDateString();
        $departure = JourneyDeparture::factory()->for($journey)->on($date)->create();
        $booking = JourneyBooking::factory()->for($journey)->travellingOn($date)->create([
            'booking_type' => JourneyBookingType::Group,
            'adults_count' => 4,
            'children_count' => 0,
            'original_price_amount' => '600.00',
        ]);

        return [$departure, $booking];
    }
}
