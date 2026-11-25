<?php

namespace Tests\Feature;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\ReassignBookingFromCancelledDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Filament\Resources\JourneyDepartureResource\RelationManagers\BookingsRelationManager;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class CancelledDepartureReassignmentTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    /** @return array{JourneyDeparture, JourneyDeparture, JourneyBooking} */
    private function fixtures(): array
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $date = now()->addDays(20)->toDateString();
        $source = JourneyDeparture::factory()->for($journey)->on($date)->create();
        $target = JourneyDeparture::factory()->for($journey)->on($date)->create();
        $booking = JourneyBooking::factory()->for($journey)->travellingOn($date)->create([
            'booking_type' => 'group', 'adults_count' => 4, 'original_price_amount' => '600.00',
        ]);
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $source, $booking);
        app(UpdateJourneyDeparture::class)->setStatus($this->journeyAdmin(), $source, JourneyDepartureStatus::Cancelled, 'Vehicle unavailable');

        return [$source, $target, $booking->fresh()];
    }

    public function test_explicit_reassignment_preserves_financial_history_and_cancellation_audit(): void
    {
        [$source, $target, $booking] = $this->fixtures();
        $snapshot = $booking->getAttributes();
        unset($snapshot['journey_departure_id'], $snapshot['updated_at']);
        $cancellation = Activity::query()->where('description', 'journey_departure.status_changed')->firstOrFail();

        app(ReassignBookingFromCancelledDeparture::class)->handle($this->journeyAdmin(), $source, $target, $booking);

        $after = $booking->fresh()->getAttributes();
        unset($after['journey_departure_id'], $after['updated_at']);
        $this->assertSame($snapshot, $after);
        $this->assertSame($target->id, $booking->fresh()->journey_departure_id);
        $this->assertSame(JourneyDepartureStatus::Cancelled, $source->fresh()->status);
        $this->assertModelExists($cancellation);
        $this->assertSame('Vehicle unavailable', $cancellation->properties['reason']);
        $event = Activity::query()->where('description', 'journey_departure.booking_reassigned')->firstOrFail();
        $this->assertSame($source->id, $event->properties['source_departure_id']);
        $this->assertSame($target->id, $event->properties['target_departure_id']);
        $this->assertSame($this->journeyAdmin()->id, $event->causer_id);
        $this->assertSame(0, $source->fresh()->passengerCount());
        $this->assertSame(4, $target->fresh()->passengerCount());
        $this->assertSame('0.00', app(JourneyDepartureCosting::class)->for($source->fresh())->revenueUsd);
        $this->assertSame('600.00', app(JourneyDepartureCosting::class)->for($target->fresh())->revenueUsd);
    }

    public static function invalidMoves(): array
    {
        return array_map(fn (string $case): array => [$case], array_combine(
            $cases = ['journey', 'date', 'capacity', 'private', 'cancelled_booking', 'completed_booking',
                'cancelled_target', 'completed_target', 'active_source', 'already_moved', 'unauthorized'], $cases));
    }

    #[DataProvider('invalidMoves')]
    public function test_incompatible_unauthorized_and_stale_moves_are_rejected_atomically(string $case): void
    {
        [$source, $target, $booking] = $this->fixtures();
        $admin = $this->journeyAdmin();
        if ($case === 'capacity') {
            JourneyBooking::factory()->for($target->journey)->create([
                'journey_departure_id' => $target->id, 'booking_type' => 'group', 'adults_count' => 5,
            ]);
        }
        match ($case) {
            'journey' => $target->forceFill(['journey_id' => $this->publishedJourney()->id])->save(),
            'date' => $target->forceFill(['departure_date' => $booking->travel_date->copy()->addDay()])->save(),
            'capacity' => $target->forceFill(['vehicle_category' => VehicleCategory::Microbus])->save(),
            'private' => $booking->forceFill(['booking_type' => 'private'])->save(),
            'cancelled_booking' => $booking->forceFill(['status' => 'cancelled'])->save(),
            'completed_booking' => $booking->forceFill(['status' => 'completed'])->save(),
            'cancelled_target' => $target->forceFill(['status' => 'cancelled'])->save(),
            'completed_target' => $target->forceFill(['status' => 'completed'])->save(),
            'active_source' => $source->forceFill(['status' => 'planned'])->save(),
            'already_moved' => $booking->forceFill(['journey_departure_id' => $target->id])->save(),
            'unauthorized' => $admin = $this->adminWith('journey_departures.view'),
        };
        $before = $booking->fresh()->getAttributes();
        $activityCount = Activity::count();

        try {
            app(ReassignBookingFromCancelledDeparture::class)->handle($admin, $source, $target, $booking);
            $this->fail('An invalid reassignment succeeded: '.$case);
        } catch (JourneyDepartureException) {
            $this->assertSame($before, $booking->fresh()->getAttributes());
            $this->assertSame($activityCount, Activity::count());
        }
    }

    public function test_filament_exposes_a_supported_reassignment_on_the_cancelled_departure(): void
    {
        [$source, $target, $booking] = $this->fixtures();
        $this->actingAs($this->journeyAdmin(), 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $source, 'pageClass' => ViewJourneyDeparture::class])
            ->callAction(TestAction::make('reassignBookingFromCancelledDeparture')->table($booking), ['target_departure_id' => $target->id])
            ->assertHasNoActionErrors()->assertNotified();

        $this->assertSame($target->id, $booking->fresh()->journey_departure_id);
    }

    public function test_filament_hides_reassignment_without_assignment_permission(): void
    {
        [$source, $target, $booking] = $this->fixtures();
        $this->actingAs($this->adminWith('journey_departures.view', 'journey_bookings.view'), 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(BookingsRelationManager::class, ['ownerRecord' => $source, 'pageClass' => ViewJourneyDeparture::class])
            ->assertActionHidden(TestAction::make('reassignBookingFromCancelledDeparture')->table($booking));

        $this->assertSame($source->id, $booking->fresh()->journey_departure_id);
    }
}
