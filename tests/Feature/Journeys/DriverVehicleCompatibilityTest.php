<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignJourneyDriver;
use App\Enums\Journeys\DriverVehicleFit;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureWorkspace;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The advisory note beside the driver selector.
 *
 * Batch 3's unified form put the driver and the departure's vehicle on one
 * screen for the first time, and the owner saw a microbus driver assigned to
 * a departure reading "Private car". That is legitimate — a roomier vehicle
 * is an ordinary substitution — but it was silent, so the office could not
 * tell a deliberate substitution from a mistake.
 *
 * What is under test is the distinction, not the rule. Four situations, one
 * of them a warning:
 *
 *   matches               the category the party needs
 *   larger_vehicle        a different, roomier one — allowed, not an error
 *   insufficient_capacity the party does not fit — warned about
 *   unknown               no capacity recorded, so nothing can be compared
 *
 * And the thing that must NOT have changed: none of the four refuses
 * anything. A driver whose van is too small can still be assigned, because
 * the office may know something this table does not.
 */
class DriverVehicleCompatibilityTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->date = now()->addDays(10)->toDateString();
        JourneyDepartureWorkspace::flush();
    }

    private function workspace(): JourneyDepartureWorkspace
    {
        JourneyDepartureWorkspace::flush();

        return app(JourneyDepartureWorkspace::class);
    }

    /**
     * A departure carrying one party of the given size.
     *
     * @return array{JourneyDeparture, Journey}
     */
    private function departureCarrying(int $adults, JourneyBookingType $type = JourneyBookingType::Group): array
    {
        $journey = $this->publishedJourney();

        $departure = JourneyDeparture::factory()->for($journey)->on($this->date)->create();

        JourneyBooking::factory()->for($journey)->travellingOn($this->date)->create([
            'journey_departure_id' => $departure->getKey(),
            'booking_type' => $type,
            'adults_count' => $adults,
            'children_count' => 0,
            'original_price_amount' => '600.00',
            'status' => JourneyBookingStatus::Confirmed,
        ]);

        return [$departure->fresh(), $journey];
    }

    private function driverSeating(?int $capacity, string $carType = 'Microbus'): Driver
    {
        return Driver::factory()->create([
            'car_type' => $carType,
            'passenger_capacity' => $capacity ?? 0,
            'is_active' => true,
        ]);
    }

    // ── The four situations ──────────────────────────────────────────────

    /**
     * A party of six needs a microbus; a driver whose van seats eight is in
     * the microbus band, so the categories agree.
     */
    public function test_a_vehicle_in_the_needed_category_reads_as_a_match(): void
    {
        [$departure] = $this->departureCarrying(6);

        $this->assertSame(
            VehicleCategory::Microbus,
            $departure->operationalVehicle(),
            'The fixture is wrong: a party of six should need a microbus.',
        );

        $this->assertSame(
            DriverVehicleFit::Matches,
            $this->workspace()->driverVehicleFit($departure, $this->driverSeating(8)),
        );
    }

    /**
     * The case the owner actually saw: a lone private party of two needs a
     * private car, and the only driver available runs a microbus. Roomier,
     * and not an error.
     */
    public function test_a_roomier_vehicle_is_not_reported_as_an_error(): void
    {
        [$departure] = $this->departureCarrying(2, JourneyBookingType::Private);

        $this->assertSame(
            VehicleCategory::PrivateCar,
            $departure->operationalVehicle(),
            'The fixture is wrong: a private party of two should need a private car.',
        );

        $fit = $this->workspace()->driverVehicleFit($departure, $this->driverSeating(8));

        $this->assertSame(DriverVehicleFit::LargerVehicle, $fit);
        $this->assertFalse($fit->isWarning(), 'A larger vehicle must not be presented as an operational error.');
    }

    /** The party does not fit. This one is a warning. */
    public function test_a_vehicle_the_party_does_not_fit_in_is_a_warning(): void
    {
        [$departure] = $this->departureCarrying(8);

        $fit = $this->workspace()->driverVehicleFit($departure, $this->driverSeating(3));

        $this->assertSame(DriverVehicleFit::InsufficientCapacity, $fit);
        $this->assertTrue($fit->isWarning());
    }

    /**
     * A capacity of zero is a record nobody filled in, not a van that seats
     * nobody. Reporting it as "insufficient" would turn a data gap into an
     * operational problem.
     */
    public function test_a_driver_with_no_recorded_capacity_is_unknown_not_insufficient(): void
    {
        [$departure] = $this->departureCarrying(4);

        $fit = $this->workspace()->driverVehicleFit($departure, $this->driverSeating(null));

        $this->assertSame(DriverVehicleFit::Unknown, $fit);
        $this->assertFalse($fit->isWarning());
    }

    /**
     * The typed car_type is free text and decides nothing. Two drivers whose
     * vans seat the same number read the same, however the office spelled
     * the vehicle.
     */
    public function test_the_free_text_car_type_does_not_decide_the_comparison(): void
    {
        [$departure] = $this->departureCarrying(6);

        $this->assertSame(
            $this->workspace()->driverVehicleFit($departure, $this->driverSeating(8, 'Microbus')),
            $this->workspace()->driverVehicleFit($departure, $this->driverSeating(8, 'هايس')),
        );
    }

    // ── Nothing to say, nothing shown ────────────────────────────────────

    /** No driver chosen: the indicator has nothing to judge. */
    public function test_no_driver_means_no_indicator(): void
    {
        [$departure] = $this->departureCarrying(4);

        $this->assertNull($this->workspace()->driverVehicleFit($departure, null));
    }

    /** No party on board yet: likewise. */
    public function test_an_empty_departure_says_nothing_about_the_vehicle(): void
    {
        $departure = JourneyDeparture::factory()->for($this->publishedJourney())->on($this->date)->create();

        $this->assertNull($this->workspace()->driverVehicleFit($departure->fresh(), $this->driverSeating(8)));
    }

    // ── It refuses nothing ───────────────────────────────────────────────

    /**
     * The whole point. The note is advisory: a driver whose van is too small
     * is still assignable, and the fee is still recorded, because the office
     * may be sending a second vehicle or know the record is stale.
     *
     * If this test ever fails, an advisory has quietly become a rule.
     */
    public function test_an_undersized_vehicle_does_not_block_the_assignment(): void
    {
        [$departure] = $this->departureCarrying(8);
        $driver = $this->driverSeating(3);

        app(AssignJourneyDriver::class)->handle(
            $departure,
            $this->journeyAdmin(),
            $driver,
            ['fee_amount' => '7400.00'],
        );

        $departure->refresh();

        $this->assertSame($driver->getKey(), $departure->driver_id);
        $this->assertSame('7400.00', $departure->agreed_transportation_fee_egp);
    }

    // ── On the form, in both languages ───────────────────────────────────

    /**
     * The note appears beside the selector the moment a driver is chosen —
     * before the save, like the same-day warning it sits under.
     */
    public function test_the_note_is_shown_in_the_cost_form_when_a_driver_is_chosen(): void
    {
        [$departure] = $this->departureCarrying(2, JourneyBookingType::Private);
        $driver = $this->driverSeating(8);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalDontSee(__('admin.journey_departures.driver_vehicle_larger_vehicle', [
                'capacity' => 8,
                'passengers' => 2,
                'vehicle' => VehicleCategory::PrivateCar->label(),
            ]))
            ->setActionData(['transportation' => ['driver_id' => $driver->getKey()]])
            ->assertMountedActionModalSee(__('admin.journey_departures.driver_vehicle_larger_vehicle', [
                'capacity' => 8,
                'passengers' => 2,
                'vehicle' => VehicleCategory::PrivateCar->label(),
            ]));
    }

    /** Every one of the four has an Arabic string of its own. */
    public function test_all_four_situations_are_translated_into_arabic(): void
    {
        foreach (DriverVehicleFit::cases() as $fit) {
            $key = 'admin.journey_departures.driver_vehicle_'.$fit->value;

            App::setLocale('en');
            $english = __($key, ['capacity' => 8, 'passengers' => 2, 'vehicle' => 'Private car']);

            App::setLocale('ar');
            $arabic = __($key, ['capacity' => 8, 'passengers' => 2, 'vehicle' => 'سيارة خاصة']);

            App::setLocale('en');

            $this->assertNotSame($key, $english, "Missing English string for {$fit->value}.");
            $this->assertNotSame($key, $arabic, "Missing Arabic string for {$fit->value}.");
            $this->assertNotSame($english, $arabic, "The Arabic string for {$fit->value} was not translated.");
        }
    }
}
