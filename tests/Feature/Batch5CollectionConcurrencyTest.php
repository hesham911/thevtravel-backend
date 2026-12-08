<?php

namespace Tests\Feature;

use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\OverrideJourneyBookingPrice;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Services\Transportation\DriverLedger;
use App\Support\Transportation\Money;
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

class Batch5CollectionConcurrencyTest extends TestCase
{
    use DatabaseMigrations, RecordsJourneyBookings;

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDatabaseName() !== 'vtravel_financial_fixes_20261125') {
            throw new RuntimeException('Collection races require the dedicated disposable concurrency database.');
        }
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('migrate:fresh', ['--no-interaction' => true]);
            RefreshDatabaseState::$migrated = true;
        });
    }

    #[TestWith(['overcollection', '400.00', '300.00', '100.00', '200.00', 2])]
    #[TestWith(['partials', '600.00', '500.00', '100.00', '400.00', 3])]
    #[TestWith(['duplicate', '400.00', '300.00', '100.00', '200.00', 2])]
    #[TestWith(['mixed_recipients', '600.00', '500.00', '100.00', '200.00', 3])]
    public function test_real_competing_customer_collections_preserve_exact_financial_effects(string $scenario, string $price, string $collected, string $outstanding, string $custody, int $count): void
    {
        $this->seedPermissions();
        $admin = $this->journeyAdmin();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $driver = Driver::factory()->create();
            $booking = JourneyBooking::factory()->create(['status' => 'confirmed', 'final_price_amount' => $price]);
            app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, ['amount' => '100.00', 'received_by' => 'company']);
            $key = 'b5-'.$booking->id;
            $operations = [
                ['kind' => 'collect', 'amount' => '200.00', 'recipient' => $scenario === 'mixed_recipients' ? 'company' : 'driver', 'driver' => $driver->id, 'key' => $scenario === 'duplicate' ? $key : null],
                ['kind' => 'collect', 'amount' => '200.00', 'recipient' => 'driver', 'driver' => $driver->id, 'key' => $scenario === 'duplicate' ? $key : null],
            ];
            $results = $this->race($admin->id, $booking->id, $operations);
            $this->assertSame($scenario === 'overcollection' ? ['recorded', 'rejected'] : ['recorded', 'recorded'], array_column($results, 'outcome'));
            $this->assertSame($count, $booking->customerCollections()->count());
            $this->assertSame($collected, $booking->fresh()->collectedAmount());
            $this->assertSame($outstanding, $booking->fresh()->outstandingCustomerAmount());
            $this->assertSame($custody, app(DriverLedger::class)->balances($driver)->companyReceivable);
            $this->assertSame($count, Activity::query()->where('description', 'journey_collection.recorded')->where('properties->journey_booking_id', $booking->id)->count());
            if ($scenario === 'duplicate') {
                $this->assertSame($results[0]['collection_id'], $results[1]['collection_id']);
            }
            if ($scenario === 'mixed_recipients') {
                $this->assertSame('300.00', Money::of($booking->customerCollections()->where('received_by', 'company')->sum('amount')));
            }
            $this->assertSame(0, JourneyCustomerCollection::query()->whereDoesntHave('booking')->count());
            fwrite(STDERR, 'B5_RACE '.json_encode(['scenario' => $scenario, 'attempt' => $attempt + 1, 'workers' => $results, 'collections' => $count, 'collected' => $collected, 'outstanding' => $outstanding, 'driver_receivable' => $custody]).PHP_EOL);
        }
    }

    #[TestWith(['adjust', true, '100.00', '250.00', 'confirmed'])]
    #[TestWith(['adjust', false, '300.00', '400.00', 'confirmed'])]
    #[TestWith(['cancel', true, '100.00', '400.00', 'cancelled'])]
    #[TestWith(['cancel', false, '300.00', '400.00', 'cancelled'])]
    public function test_collection_serializes_with_price_adjustment_and_cancellation(string $kind, bool $changeFirst, string $collected, string $price, string $status): void
    {
        $this->seedPermissions();
        $admin = $this->journeyAdmin();
        $booking = JourneyBooking::factory()->create(['status' => 'confirmed', 'final_price_amount' => '400.00']);
        app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, ['amount' => '100.00']);
        $change = ['kind' => $kind];
        $collect = ['kind' => 'collect', 'amount' => '200.00', 'recipient' => 'company', 'driver' => null, 'key' => null];
        $results = $this->race($admin->id, $booking->id, $changeFirst ? [$change, $collect] : [$collect, $change]);
        $expected = $kind === 'adjust' ? ($changeFirst ? ['adjusted', 'rejected'] : ['recorded', 'rejected'])
            : ($changeFirst ? ['cancelled', 'rejected'] : ['recorded', 'cancelled']);
        $this->assertSame($expected, array_column($results, 'outcome'));
        $this->assertSame($collected, $booking->fresh()->collectedAmount());
        $this->assertSame($price, $booking->fresh()->final_price_amount);
        $this->assertSame($status, $booking->fresh()->status->value);
        $this->assertSame($collected === '100.00' ? 1 : 2, $booking->customerCollections()->count());
        fwrite(STDERR, 'B5_RACE '.json_encode(['scenario' => $kind, 'change_first' => $changeFirst, 'workers' => $results, 'collected' => $collected, 'price' => $price, 'status' => $status]).PHP_EOL);
    }

    /**
     * The first worker pauses only after the ACTION's own FOR UPDATE has
     * acquired its lock. The second then enters its real action and must
     * wait on that lock. No test-owned lock can conceal a missing action lock.
     *
     * @param  list<array<string, mixed>>  $operations
     * @return list<array<string, mixed>>
     */
    private function race(int $adminId, int $bookingId, array $operations): array
    {
        $connection = config('database.connections.mysql');
        $directory = sys_get_temp_dir().'/b5-collections-'.bin2hex(random_bytes(8));
        File::makeDirectory($directory);
        $tasks = [];
        foreach ($operations as $worker => $operation) {
            $tasks[] = static function () use ($connection, $directory, $adminId, $bookingId, $operation, $worker): array {
                config(['database.default' => 'mysql', 'database.connections.mysql' => $connection, 'cache.default' => 'array', 'mail.default' => 'array', 'queue.default' => 'sync']);
                DB::purge('mysql');
                if (DB::connection()->getDatabaseName() !== 'vtravel_financial_fixes_20261125') {
                    throw new RuntimeException('Collection worker refused unsafe database.');
                }
                $connectionId = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
                $admin = Admin::findOrFail($adminId);
                $booking = JourneyBooking::with('customerCollections')->findOrFail($bookingId);
                $deadline = microtime(true) + 15;
                $waitFor = static function (string $file) use ($deadline): void {
                    while (! is_file($file)) {
                        if (microtime(true) > $deadline) {
                            throw new RuntimeException('Collection race synchronization timed out.');
                        }
                        usleep(10000);
                    }
                };
                file_put_contents($directory.'/ready-'.$worker, 'ready');
                $waitFor($directory.'/ready-'.(1 - $worker));
                $lockMilliseconds = null;
                DB::listen(static function (QueryExecuted $query) use ($worker, $directory, $waitFor, &$lockMilliseconds): void {
                    if ($lockMilliseconds !== null || ! str_contains($query->sql, 'from `journey_bookings`') || ! str_contains($query->sql, 'for update')) {
                        return;
                    }
                    $lockMilliseconds = $query->time;
                    if ($worker === 0) {
                        file_put_contents($directory.'/locked', 'locked');
                        $waitFor($directory.'/attempting');
                        usleep(300000);
                    }
                });
                if ($worker === 1) {
                    $waitFor($directory.'/locked');
                    file_put_contents($directory.'/attempting', 'attempting');
                }
                $collectionId = null;
                $reason = null;
                try {
                    if ($operation['kind'] === 'adjust') {
                        app(OverrideJourneyBookingPrice::class)->handle($booking, $admin, '250.00', 'TEST ONLY concurrent agreed-price adjustment');
                        $outcome = 'adjusted';
                    } elseif ($operation['kind'] === 'cancel') {
                        app(CancelJourneyBooking::class)->handle($booking, $admin, 'TEST ONLY concurrent cancellation');
                        $outcome = 'cancelled';
                    } else {
                        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $admin, [
                            'amount' => $operation['amount'], 'received_by' => $operation['recipient'],
                            'driver_id' => $operation['driver'], 'idempotency_key' => $operation['key'],
                        ]);
                        $collectionId = $collection->id;
                        $outcome = 'recorded';
                    }
                } catch (JourneyFinanceException|JourneyBookingException $exception) {
                    $outcome = 'rejected';
                    $reason = $exception->getMessage();
                }

                return ['outcome' => $outcome, 'pid' => getmypid(), 'connection' => $connectionId, 'lock_ms' => $lockMilliseconds, 'collection_id' => $collectionId, 'reason' => $reason];
            };
        }
        try {
            $results = Concurrency::driver('process')->run($tasks, timeout: 30);
            $this->assertCount(2, array_unique(array_column($results, 'pid')));
            $this->assertCount(2, array_unique(array_column($results, 'connection')));
            $this->assertNotNull($results[0]['lock_ms']);
            $this->assertGreaterThanOrEqual(150, $results[1]['lock_ms']);

            return $results;
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
