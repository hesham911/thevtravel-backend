<?php

namespace Tests\Feature\Journeys;

use App\Enums\Transportation\CashHandoverEntryType;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Models\JourneyCustomerCollection;
use App\Models\JourneyReview;
use App\Models\TransportationBooking;
use App\Services\Transportation\DriverLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The demo-data cleanup command.
 *
 * What is tested here is mostly what the command REFUSES to do, because
 * that is where the damage would be: taking a booking nobody marked as
 * demo, or unpicking a handover that might have settled real cash.
 */
class PurgeJourneyDemoDataCommandTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private const TAG = '[verification-data]';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
    }

    private function command(array $options = []): PendingCommand
    {
        return $this->artisan('journeys:purge-demo-data', array_merge([
            '--confirm-database' => DB::connection()->getDatabaseName(),
        ], $options));
    }

    public function test_it_refuses_without_the_database_named(): void
    {
        $this->artisan('journeys:purge-demo-data')->assertFailed();
    }

    public function test_it_refuses_when_the_named_database_is_not_the_one_connected(): void
    {
        $this->artisan('journeys:purge-demo-data', ['--confirm-database' => 'some_other_database'])
            ->assertFailed();
    }

    public function test_a_booking_nobody_marked_as_demo_is_never_touched(): void
    {
        $real = JourneyBooking::factory()->confirmed()->create(['admin_notes' => 'Customer rang about the pickup.']);
        $demo = JourneyBooking::factory()->confirmed()->create(['admin_notes' => self::TAG.' scenario']);

        $this->command(['--execute' => true])->assertSuccessful();

        $this->assertDatabaseHas('journey_bookings', ['id' => $real->getKey()]);
        $this->assertDatabaseMissing('journey_bookings', ['id' => $demo->getKey()]);
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create(['admin_notes' => self::TAG.' scenario']);
        JourneyReview::factory()->create(['journey_booking_id' => $booking->getKey(), 'journey_id' => $booking->journey_id]);

        $this->command()->assertSuccessful();

        $this->assertDatabaseHas('journey_bookings', ['id' => $booking->getKey()]);
        $this->assertSame(1, JourneyReview::query()->count());
    }

    public function test_it_removes_a_demo_booking_with_everything_hanging_off_it(): void
    {
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->completed()
            ->onCompletedDeparture(transportationFee: '400.00', driver: $driver)
            ->create([
                'admin_notes' => self::TAG.' scenario',
                'final_price_amount' => '8000.00',
            ]);
        $departure = $booking->departure;
        $review = JourneyReview::factory()->published()->create([
            'journey_booking_id' => $booking->getKey(),
            'journey_id' => $booking->journey_id,
        ]);
        JourneyCustomerCollection::factory()->create([
            'journey_booking_id' => $booking->getKey(),
            'driver_id' => $driver->getKey(),
            'amount' => '8000.00',
        ]);

        $this->command(['--execute' => true])->assertSuccessful();

        $this->assertDatabaseMissing('journey_bookings', ['id' => $booking->getKey()]);
        // The operation goes with it: every booking on it was demo data, so
        // the earning it carried must not survive its passengers.
        $this->assertDatabaseMissing('journey_departures', ['id' => $departure->getKey()]);
        $this->assertDatabaseMissing('journey_reviews', ['id' => $review->getKey()]);
        $this->assertSame(0, JourneyCustomerCollection::query()->count());
        // Nothing is left pointing at a booking that no longer exists.
        $this->assertSame(0, JourneyBookingChild::query()->count());

        // And the driver's account comes back to nothing rather than to a
        // figure explained by records that are gone.
        $balances = app(DriverLedger::class)->balances($driver->refresh());
        $this->assertSame('0.00', $balances->companyReceivable);
        $this->assertSame('0.00', $balances->driverPayable);
    }

    public function test_a_driver_with_real_work_and_a_handover_is_flagged_instead_of_unpicked(): void
    {
        $driver = Driver::factory()->create();

        // Real transportation work for this driver.
        TransportationBooking::factory()->create([
            'status' => TransportationBookingStatus::Completed,
            'confirmed_price_usd' => '100.00',
            'driver_id' => $driver->getKey(),
            'completed_driver_id' => $driver->getKey(),
            'driver_commission_amount_usd' => '20.00',
            'completed_at' => now()->subDay(),
        ]);
        // A handover covering cash from both kinds of work.
        DriverCashHandover::factory()->create(['driver_id' => $driver->getKey(), 'amount_usd' => '50.00']);

        $demo = JourneyBooking::factory()->completed()
            ->onCompletedDeparture(driver: $driver)
            ->create(['admin_notes' => self::TAG.' scenario']);

        // It stops rather than guessing which part of the handover was demo.
        $this->command(['--execute' => true])->assertFailed();

        $this->assertDatabaseHas('journey_bookings', ['id' => $demo->getKey()]);
        $this->assertSame(1, DriverCashHandover::query()->count());
    }

    public function test_the_balances_it_predicts_are_the_balances_that_result(): void
    {
        $driver = Driver::factory()->create();
        $booking = JourneyBooking::factory()->completed()
            ->onCompletedDeparture(transportationFee: '400.00', driver: $driver)
            ->create([
                'admin_notes' => self::TAG.' scenario',
                'final_price_amount' => '8000.00',
            ]);
        JourneyCustomerCollection::factory()->create([
            'journey_booking_id' => $booking->getKey(),
            'driver_id' => $driver->getKey(),
            'amount' => '8000.00',
        ]);
        // Cash handed over, and a reversal that corrected part of it. Both
        // rows count in the ledger, so both have to be accounted for when
        // the command works out what the balances would become.
        DriverCashHandover::factory()->create(['driver_id' => $driver->getKey(), 'amount_usd' => '5000.00']);
        DriverCashHandover::factory()->create([
            'driver_id' => $driver->getKey(),
            'entry_type' => CashHandoverEntryType::Reversal,
            'amount_usd' => '1000.00',
        ]);

        $before = app(DriverLedger::class)->balances($driver);
        $this->assertSame('4000.00', $before->companyReceivable);

        // The dry run prints the figures it is predicting.
        $this->command()->expectsOutputToContain('0.00')->assertSuccessful();

        $this->command(['--execute' => true])->assertSuccessful();

        // And the ledger agrees once the rows are gone: nothing left over,
        // and nothing that cannot be explained by what remains.
        $after = app(DriverLedger::class)->balances($driver->refresh());
        $this->assertSame('0.00', $after->companyReceivable);
        $this->assertSame('0.00', $after->driverPayable);
        $this->assertSame(0, DriverCashHandover::query()->count());
    }

    public function test_an_extra_reference_can_be_named_for_a_booking_that_carries_no_tag(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create(['admin_notes' => null]);

        $this->command(['--execute' => true])->assertSuccessful();
        $this->assertDatabaseHas('journey_bookings', ['id' => $booking->getKey()]);

        $this->command(['--execute' => true, '--reference' => [$booking->reference]])->assertSuccessful();
        $this->assertDatabaseMissing('journey_bookings', ['id' => $booking->getKey()]);
    }
}
