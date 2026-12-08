<?php

namespace Tests\Feature;

use App\Models\Journey;
use App\Models\JourneyDeparture;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class Batch5MigrationGuardTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDatabaseName() !== 'vtravel_testing' || DB::selectOne('SELECT DATABASE() AS db')->db !== 'vtravel_testing') {
            throw new RuntimeException('Migration verification requires the disposable testing database.');
        }
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(function (): void {
            $this->artisan('migrate:fresh', ['--no-interaction' => true]);
            RefreshDatabaseState::$migrated = true;
        });
    }

    public function test_currency_rename_refuses_recorded_usd_without_modifying_the_agreement(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->string('currency')->nullable();
            $table->decimal('agreed_driver_fee_amount', 12, 2)->nullable();
        });
        $departure = JourneyDeparture::factory()->create();
        DB::table('journey_departures')->where('id', $departure->id)->update(['currency' => 'USD', 'agreed_driver_fee_amount' => '200.00']);
        $migration = require database_path('migrations/2026_12_06_110000_correct_journey_operational_financial_model.php');
        try {
            $migration->up();
            $this->fail('A rename must not reinterpret USD as EGP.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to reinterpret recorded money', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('journey_departures', 'currency'));
        $this->assertDatabaseHas('journey_departures', ['id' => $departure->id, 'currency' => 'USD', 'agreed_driver_fee_amount' => '200.00', 'agreed_transportation_fee_egp' => null]);
    }

    public function test_uncombined_vehicle_cost_refuses_destructive_column_removal(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->decimal('actual_vehicle_cost_egp', 12, 2)->nullable();
        });
        $departure = JourneyDeparture::factory()->create();
        DB::table('journey_departures')->where('id', $departure->id)->update(['actual_vehicle_cost_egp' => '9000.00']);
        $migration = require database_path('migrations/2026_12_06_110000_correct_journey_operational_financial_model.php');
        try {
            $migration->up();
            $this->fail('A recorded vehicle cost must not be silently discarded.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to drop actual_vehicle_cost_egp', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('journey_departures', 'actual_vehicle_cost_egp'));
        $this->assertDatabaseHas('journey_departures', ['id' => $departure->id, 'actual_vehicle_cost_egp' => '9000.00']);
    }

    public function test_unidentified_legacy_expense_refuses_consolidation_before_any_data_is_written(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            $table->json('expense_components')->nullable();
        });
        $journey = Journey::factory()->create(['operating_cost_items' => []]);
        $legacy = json_encode([['label' => 'TEST ONLY legacy unkeyed cost', 'cost_egp' => '500.00']]);
        DB::table('journeys')->where('id', $journey->id)->update(['expense_components' => $legacy]);
        $migration = require database_path('migrations/2026_12_07_100200_consolidate_legacy_journey_structures.php');
        try {
            $migration->up();
            $this->fail('An unidentified historical expense must not be discarded.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Refusing to drop journeys.expense_components', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('journeys', 'expense_components'));
        $this->assertSame([], $journey->fresh()->operating_cost_items);
        $this->assertEquals(json_decode($legacy, true), json_decode(DB::table('journeys')->where('id', $journey->id)->value('expense_components'), true));
    }
}
