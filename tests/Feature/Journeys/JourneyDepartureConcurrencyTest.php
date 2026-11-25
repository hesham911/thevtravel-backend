<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\UpdateJourneyBookingSchedule;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyDepartureConcurrencyTest extends TestCase
{
    use DatabaseMigrations, RecordsJourneyBookings;

    /** The legacy removal migration is irreversible; rebuild only the disposable test database. */
    public function runDatabaseMigrations(): void
    {
        $this->beforeRefreshingDatabase();
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('migrate:fresh', ['--no-interaction' => true]);
            RefreshDatabaseState::$migrated = true;
        });
    }

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDatabaseName() !== 'vtravel_testing'
            && preg_match('/\Avtravel_financial_(?:audit|fixes)_[0-9]{8}\z/', DB::connection()->getDatabaseName()) !== 1) {
            throw new RuntimeException('Concurrency checks require an explicitly allowed disposable test database.');
        }
    }

    public function test_simultaneous_workers_cannot_exceed_departure_capacity(): void
    {
        $this->seedPermissions();
        $journey = $this->journeyWithMinibus();
        $departure = $this->departure($journey);
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $this->booking($journey, 9));
        $first = $this->booking($journey, 4);
        $second = $this->booking($journey, 4);
        $prices = [$first->fresh()->original_price_breakdown, $second->fresh()->original_price_breakdown];

        $results = $this->race([
            [$departure->id, $first->id],
            [$departure->id, $second->id],
        ]);

        $this->assertEqualsCanonicalizing(['assigned', 'rejected'], array_column($results, 'outcome'));
        $this->assertCount(2, array_unique(array_column($results, 'pid')));
        $this->assertSame(13, $departure->fresh()->passengerCount());
        $this->assertSame(1, JourneyBooking::whereKey([$first->id, $second->id])->whereNotNull('journey_departure_id')->count());
        $this->assertSame($prices, [$first->fresh()->original_price_breakdown, $second->fresh()->original_price_breakdown]);
    }

    public function test_simultaneous_workers_cannot_assign_one_booking_to_two_departures(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $first = $this->departure($journey);
        $second = $this->departure($journey);
        $booking = $this->booking($journey, 4);
        $snapshot = $booking->fresh()->original_price_breakdown;

        $results = $this->race([
            [$first->id, $booking->id],
            [$second->id, $booking->id],
        ]);

        $this->assertEqualsCanonicalizing(['assigned', 'rejected'], array_column($results, 'outcome'));
        $this->assertCount(2, array_unique(array_column($results, 'pid')));
        $this->assertEqualsCanonicalizing([0, 4], [$first->fresh()->passengerCount(), $second->fresh()->passengerCount()]);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
        $this->assertSame('600.00', $booking->fresh()->original_price_amount);
    }

    public function test_assignment_rechecks_a_concurrently_cancelled_booking(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $booking = $this->booking($journey, 4);
        $snapshot = $booking->fresh()->original_price_breakdown;
        $results = $this->race([[$departure->id, $booking->id], [$departure->id, $booking->id]], 'cancel');
        $this->assertEqualsCanonicalizing(['rejected', 'cancel'], array_column($results, 'outcome'));
        $this->assertTrue($booking->fresh()->isCancelled());
        $this->assertSame(0, $departure->fresh()->passengerCount());
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
    }

    public function test_assignment_rechecks_a_concurrently_changed_travel_date(): void
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $booking = $this->booking($journey, 4);
        $snapshot = $booking->fresh()->original_price_breakdown;
        $results = $this->race([[$departure->id, $booking->id], [$departure->id, $booking->id]], 'reschedule');
        $this->assertEqualsCanonicalizing(['rejected', 'reschedule'], array_column($results, 'outcome'));
        $this->assertNull($booking->fresh()->journey_departure_id);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
    }

    private function departure(Journey $journey): JourneyDeparture
    {
        return app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, now()->addWeeks(3)->toDateString());
    }

    private function booking(Journey $journey, int $adults): JourneyBooking
    {
        return app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->id,
            'full_name' => 'Concurrent assignment traveler',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'travel_date' => now()->addWeeks(3)->toDateString(),
            'booking_type' => 'group',
            'adults_count' => $adults,
        ], $this->journeyAdmin());
    }

    /**
     * Committed fixtures are necessary because separate PHP workers cannot
     * see a RefreshDatabase transaction. Both workers load stale records
     * before the barrier; a brief hold after acquiring the real MySQL lock
     * makes the competing action run while that lock is still held.
     *
     * @param  list<array{0: int, 1: int}>  $assignments
     * @return list<array{outcome: string, pid: int}>
     */
    private function race(array $assignments, string $operation = 'assign'): array
    {
        $connection = config('database.connections.mysql');
        $adminId = $this->journeyAdmin()->id;
        $directory = sys_get_temp_dir().'/journey-assignment-'.bin2hex(random_bytes(8));
        File::makeDirectory($directory);
        $tasks = [];

        foreach ($assignments as $worker => [$departureId, $bookingId]) {
            $tasks[] = static function () use ($connection, $adminId, $directory, $worker, $departureId, $bookingId, $operation): array {
                config(['database.default' => 'mysql', 'database.connections.mysql' => $connection, 'cache.default' => 'array']);
                DB::purge('mysql');
                if (DB::connection()->getDatabaseName() !== 'vtravel_testing'
            && preg_match('/\Avtravel_financial_(?:audit|fixes)_[0-9]{8}\z/', DB::connection()->getDatabaseName()) !== 1) {
                    throw new RuntimeException('Worker refused a non-test database.');
                }
                $admin = Admin::findOrFail($adminId);
                $departure = JourneyDeparture::findOrFail($departureId);
                $booking = JourneyBooking::findOrFail($bookingId);
                file_put_contents($directory.'/'.$worker, 'ready');
                $deadline = microtime(true) + 10;
                while (count(glob($directory.'/*')) < 2) {
                    if (microtime(true) > $deadline) {
                        throw new RuntimeException('The competing worker did not reach the barrier.');
                    }
                    usleep(10000);
                }
                if ($operation !== 'assign' && $worker === 0) {
                    $deadline = microtime(true) + 10;
                    while (! file_exists($directory.'/mutation-locked')) {
                        if (microtime(true) > $deadline) {
                            throw new RuntimeException('Mutation did not acquire its booking lock.');
                        }
                        usleep(10000);
                    }
                }
                DB::listen(static function (QueryExecuted $query) use ($directory, $operation, $worker): void {
                    if ($operation !== 'assign' && $worker === 1 && str_contains($query->sql, 'from `journey_bookings`') && str_contains($query->sql, 'for update')) {
                        file_put_contents($directory.'/mutation-locked', 'locked');
                        usleep(300000);
                    }
                    if (str_contains($query->sql, 'from `journey_departures`') && str_contains($query->sql, 'for update')) {
                        usleep(300000);
                    }
                });

                try {
                    if ($worker === 1 && $operation === 'cancel') {
                        app(CancelJourneyBooking::class)->handle($booking, $admin, 'Isolated concurrency test');

                        return ['outcome' => $operation, 'pid' => getmypid()];
                    }
                    if ($worker === 1 && $operation === 'reschedule') {
                        app(UpdateJourneyBookingSchedule::class)->handle($booking, $admin, $booking->travel_date->copy()->addDay());

                        return ['outcome' => $operation, 'pid' => getmypid()];
                    }
                    app(AssignBookingToDeparture::class)->handle($admin, $departure, $booking);

                    return ['outcome' => 'assigned', 'pid' => getmypid()];
                } catch (JourneyDepartureException) {
                    return ['outcome' => 'rejected', 'pid' => getmypid()];
                }
            };
        }

        try {
            return Concurrency::driver('process')->run($tasks, timeout: 20);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
