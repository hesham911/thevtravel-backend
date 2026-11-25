<?php

namespace Tests\Feature;

use App\Actions\Journeys\ReassignBookingFromCancelledDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Actions\Transportation\CloseDriverMonthlyStatement;
use App\Actions\Transportation\RecordDriverCashHandover;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TransportationBooking;
use App\Models\TransportationCustomerCollection;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Transportation\DriverStatementBuilder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class FinancialIntegrityConcurrencyTest extends TestCase
{
    use DatabaseMigrations, RecordsJourneyBookings;

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDatabaseName() !== 'vtravel_financial_fixes_20261125') {
            throw new RuntimeException('Concurrency checks require the dedicated disposable fixes database.');
        }
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('migrate:fresh', ['--no-interaction' => true]);
            RefreshDatabaseState::$migrated = true;
        });
    }

    #[TestWith(['close_first', '500.00'])]
    #[TestWith(['post_first', '400.00'])]
    public function test_closure_and_backdated_posting_serialize_in_both_orders(string $mode, string $closing): void
    {
        $this->seedPermissions();
        $admin = $this->journeyAdmin();
        $admin->givePermissionTo('driver_settlements.close');
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->confirmed(500)->assignedTo($driver)->create();
        TransportationCustomerCollection::factory()->forBooking($booking)->create(['collected_at' => '2026-09-01 12:00:00']);
        $statement = DriverMonthlyStatement::forPeriod($driver, 2026, 9);

        $results = $this->race($admin->id, $mode, [[$statement->id, $driver->id], [$statement->id, $driver->id]]);

        $this->assertEqualsCanonicalizing($mode === 'close_first' ? ['closed', 'rejected'] : ['posted', 'closed'], array_column($results, 'outcome'));
        $this->assertCount(2, array_unique(array_column($results, 'pid')));
        $this->assertTrue($statement->fresh()->isClosed());
        $this->assertSame($closing, app(DriverStatementBuilder::class)->forStatement($statement->fresh())->closing->companyReceivable);
        $audit = Activity::query()->where('description', 'driver_statement.closed')->firstOrFail();
        $this->assertSame($closing, $audit->properties['company_receivable_at_close']);
    }

    public function test_two_operators_cannot_reassign_the_same_booking_twice(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $source = JourneyDeparture::factory()->for($journey)->create(['status' => 'cancelled']);
        $first = JourneyDeparture::factory()->for($journey)->on($source->departure_date->toDateString())->create();
        $second = JourneyDeparture::factory()->for($journey)->on($source->departure_date->toDateString())->create();
        $booking = $this->booking($journey, $source, 4);
        $snapshot = $booking->fresh()->original_price_breakdown;

        $results = $this->race($this->journeyAdmin()->id, 'reassign', [[$source->id, $first->id, $booking->id], [$source->id, $second->id, $booking->id]]);

        $this->assertEqualsCanonicalizing(['reassigned', 'rejected'], array_column($results, 'outcome'));
        $this->assertCount(2, array_unique(array_column($results, 'pid')));
        $this->assertEqualsCanonicalizing([0, 4], [$first->fresh()->passengerCount(), $second->fresh()->passengerCount()]);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
        $this->assertSame(1, Activity::query()->where('description', 'journey_departure.booking_reassigned')->count());
    }

    public function test_competing_reassignments_cannot_overfill_the_replacement_departure(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $source = JourneyDeparture::factory()->for($journey)->create(['status' => 'cancelled']);
        $target = JourneyDeparture::factory()->for($journey)->on($source->departure_date->toDateString())->create();
        $this->booking($journey, $target, 9);
        $first = $this->booking($journey, $source, 4);
        $second = $this->booking($journey, $source, 4);

        $results = $this->race($this->journeyAdmin()->id, 'reassign', [[$source->id, $target->id, $first->id], [$source->id, $target->id, $second->id]]);

        $this->assertEqualsCanonicalizing(['reassigned', 'rejected'], array_column($results, 'outcome'));
        $this->assertCount(2, array_unique(array_column($results, 'pid')));
        $this->assertSame(13, $target->fresh()->passengerCount());
        $this->assertSame(4, $source->fresh()->passengerCount());
    }

    public function test_concurrent_first_actual_recordings_cannot_replace_the_first_fx_snapshot(): void
    {
        $this->seedPermissions();
        $departure = JourneyDeparture::factory()->for($this->publishedJourney())->create();

        $results = $this->race($this->journeyAdmin()->id, 'fx', [[$departure->id], [$departure->id]]);

        $this->assertEqualsCanonicalizing(['recorded', 'rejected'], array_column($results, 'outcome'));
        $this->assertCount(2, array_unique(array_column($results, 'pid')));
        $rate = $departure->fresh()->actual_egp_per_usd;
        $this->assertContains($rate, ['50.0000', '60.0000']);
        $before = app(JourneyDepartureCosting::class)->for($departure->fresh())->actualCostUsd;
        $this->configureExchangeRate('70');
        $this->assertSame($before, app(JourneyDepartureCosting::class)->for($departure->fresh())->actualCostUsd);
        $this->assertSame(1, Activity::query()->where('description', 'journey_departure.actual_costs_recorded')->count());
    }

    private function booking(Journey $journey, JourneyDeparture $departure, int $adults): JourneyBooking
    {
        return JourneyBooking::factory()->for($journey)->travellingOn($departure->departure_date->toDateString())->create([
            'journey_departure_id' => $departure->id, 'booking_type' => 'group', 'adults_count' => $adults,
            'original_price_amount' => '600.00',
        ]);
    }

    /**
     * @param  list<list<int>>  $arguments
     * @return list<array{outcome: string, pid: int}>
     */
    private function race(int $adminId, string $mode, array $arguments): array
    {
        $connection = config('database.connections.mysql');
        $directory = sys_get_temp_dir().'/financial-fixes-'.bin2hex(random_bytes(8));
        File::makeDirectory($directory);
        $tasks = [];
        foreach ($arguments as $worker => $ids) {
            $tasks[] = static function () use ($connection, $directory, $adminId, $mode, $worker, $ids): array {
                config(['database.default' => 'mysql', 'database.connections.mysql' => $connection, 'cache.default' => 'array']);
                DB::purge('mysql');
                if (DB::connection()->getDatabaseName() !== 'vtravel_financial_fixes_20261125') {
                    throw new RuntimeException('Worker refused a non-disposable database.');
                }
                $admin = Admin::findOrFail($adminId);
                if ($mode === 'fx') {
                    $departure = JourneyDeparture::findOrFail($ids[0]);
                } elseif ($mode === 'reassign') {
                    $source = JourneyDeparture::findOrFail($ids[0]);
                    $target = JourneyDeparture::findOrFail($ids[1]);
                    $booking = JourneyBooking::findOrFail($ids[2]);
                } else {
                    $statement = DriverMonthlyStatement::findOrFail($ids[0]);
                    $driver = Driver::findOrFail($ids[1]);
                }
                file_put_contents($directory.'/ready-'.$worker, 'ready');
                $deadline = microtime(true) + 10;
                while (count(glob($directory.'/ready-*')) < 2) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('Worker barrier timed out.');
                    }
                    usleep(10000);
                }
                if (in_array($mode, ['close_first', 'post_first'], true) && $worker === 1) {
                    while (! file_exists($directory.'/locked')) {
                        if (microtime(true) > $deadline) {
                            throw new RuntimeException('First worker did not acquire the account lock.');
                        }
                        usleep(10000);
                    }
                }
                DB::listen(static function (QueryExecuted $query) use ($mode, $worker, $directory): void {
                    $table = match ($mode) {
                        'reassign' => 'journey_bookings', 'fx' => 'journey_departures', default => 'drivers'
                    };
                    if ($worker === 0 && str_contains($query->sql, 'from `'.$table.'`') && str_contains($query->sql, 'for update') && ! file_exists($directory.'/locked')) {
                        file_put_contents($directory.'/locked', 'locked');
                        usleep(300000);
                    }
                });
                try {
                    if ($mode === 'fx') {
                        app(UpdateJourneyDeparture::class)->recordActualCosts($admin, $departure, vehicleCost: '24000', egpPerUsd: $worker === 0 ? '50' : '60');
                        $outcome = 'recorded';
                    } elseif ($mode === 'reassign') {
                        app(ReassignBookingFromCancelledDeparture::class)->handle($admin, $source, $target, $booking);
                        $outcome = 'reassigned';
                    } elseif (($mode === 'close_first' && $worker === 0) || ($mode === 'post_first' && $worker === 1)) {
                        app(CloseDriverMonthlyStatement::class)->handle($statement, $admin);
                        $outcome = 'closed';
                    } else {
                        app(RecordDriverCashHandover::class)->handle($driver, $admin, ['amount_usd' => '100.00', 'handed_over_at' => '2026-09-20 12:00:00']);
                        $outcome = 'posted';
                    }
                } catch (JourneyDepartureException|TransportationFinanceException) {
                    $outcome = 'rejected';
                }

                return ['outcome' => $outcome, 'pid' => getmypid()];
            };
        }
        try {
            return Concurrency::driver('process')->run($tasks, timeout: 20);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
