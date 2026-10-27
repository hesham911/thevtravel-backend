<?php

namespace Tests\Feature\Transportation;

use App\DTOs\Transportation\DriverMonthlyStatementData;
use App\Models\Driver;
use App\Models\DriverMonthlyStatement;
use App\Services\Transportation\DriverStatementBuilder;
use App\Support\Transportation\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

/**
 * The monthly statement, and the two things it most easily gets wrong.
 *
 * One: each entry belongs to the month it actually happened in. An October
 * collection or handover against a September trip is October activity, and
 * attributing it to September would make both months wrong.
 *
 * Two: outstanding balances carry forward. A month opens with whatever was
 * still owed when it began, and nothing is lost at the boundary.
 *
 * The clock is moved with Carbon::setTestNow rather than by backdating rows,
 * so the statements are built from entries the real actions posted — the
 * month each one lands in is decided the same way it would be in production.
 */
class DriverMonthlyStatementTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPermissions();
        $this->configureCommission('20.00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── Activity belongs to the month it happened in ───────────────────────

    public function test_a_statement_shows_only_the_trips_completed_in_its_month(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-10 09:00:00');
        $september = $this->confirmedBooking($driver, '100.00');
        $this->complete($september);

        Carbon::setTestNow('2026-10-12 09:00:00');
        $october = $this->confirmedBooking($driver, '300.00');
        $this->complete($october);

        $statement = $this->statement($driver, 2026, 9);

        $this->assertCount(1, $statement->completedBookings);
        $this->assertSame($september->getKey(), $statement->completedBookings->first()->getKey());
        $this->assertSame('100.00', $statement->completedRevenue());
        $this->assertSame('20.00', $statement->earnedCommissions());
    }

    public function test_an_october_collection_against_a_september_trip_is_october_activity(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-20 09:00:00');
        $booking = $this->confirmedBooking($driver, '400.00');
        $this->complete($booking);

        // The cash is recorded in October, for a trip completed in September.
        Carbon::setTestNow('2026-10-03 11:00:00');
        $this->recordCollection($booking->refresh());

        $september = $this->statement($driver, 2026, 9);
        $october = $this->statement($driver, 2026, 10);

        // September keeps the trip and the commission it earned...
        $this->assertSame('400.00', $september->completedRevenue());
        $this->assertSame('80.00', $september->earnedCommissions());
        $this->assertSame('0.00', $september->collectionsTotal());
        $this->assertCount(0, $september->collections);

        // ...and October gets the collection, with no trip of its own.
        $this->assertSame('0.00', $october->completedRevenue());
        $this->assertSame('400.00', $october->collectionsTotal());
        $this->assertCount(1, $october->collections);
    }

    public function test_an_october_handover_against_september_cash_is_october_activity(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-15 09:00:00');
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        Carbon::setTestNow('2026-10-05 10:00:00');
        $this->recordHandover($driver, '500.00');

        $september = $this->statement($driver, 2026, 9);
        $october = $this->statement($driver, 2026, 10);

        $this->assertSame('500.00', $september->collectionsTotal());
        $this->assertSame('0.00', $september->handoversTotal());
        $this->assertSame('0.00', $october->collectionsTotal());
        $this->assertSame('500.00', $october->handoversTotal());
    }

    // ── Carry forward ──────────────────────────────────────────────────────

    public function test_outstanding_balances_carry_forward_into_the_next_month(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-15 09:00:00');
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());
        $this->recordHandover($driver, '200.00');

        Carbon::setTestNow('2026-10-05 10:00:00');

        $september = $this->statement($driver, 2026, 9);
        $october = $this->statement($driver, 2026, 10);

        // September starts from nothing and ends owing 300 / 100.
        $this->assertSame('0.00', $september->opening->companyReceivable);
        $this->assertSame('0.00', $september->opening->driverPayable);
        $this->assertSame('300.00', $september->closing->companyReceivable);
        $this->assertSame('100.00', $september->closing->driverPayable);

        // October opens on exactly those figures — nothing is lost at the
        // boundary and nothing is counted again.
        $this->assertSame('300.00', $october->opening->companyReceivable);
        $this->assertSame('100.00', $october->opening->driverPayable);
        $this->assertSame('0.00', $october->collectionsTotal());
        $this->assertSame('0.00', $october->earnedCommissions());
        $this->assertSame('300.00', $october->closing->companyReceivable);
        $this->assertSame('100.00', $october->closing->driverPayable);
    }

    public function test_a_month_reconciles_its_opening_activity_and_closing_figures(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-10 09:00:00');
        $first = $this->confirmedBooking($driver, '600.00');
        $this->complete($first);
        $this->recordCollection($first->refresh());

        Carbon::setTestNow('2026-10-08 09:00:00');
        $second = $this->confirmedBooking($driver, '400.00');
        $this->complete($second);
        $this->recordCollection($second->refresh());
        $this->recordHandover($driver, '700.00');
        $this->applyOffset($driver, '150.00');

        $october = $this->statement($driver, 2026, 10);

        $this->assertTrue($october->reconciles());

        // Opening 600/120, plus 400 collected and 80 earned, less 700 handed
        // over and a 150 offset on both sides.
        $this->assertSame('600.00', $october->opening->companyReceivable);
        $this->assertSame('120.00', $october->opening->driverPayable);
        $this->assertSame('150.00', $october->closing->companyReceivable);
        $this->assertSame('50.00', $october->closing->driverPayable);
    }

    public function test_a_statement_for_a_past_month_is_unaffected_by_later_activity(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-10 09:00:00');
        $booking = $this->confirmedBooking($driver, '300.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        $before = $this->statement($driver, 2026, 9);
        $this->assertSame('300.00', $before->closing->companyReceivable);

        Carbon::setTestNow('2026-11-02 09:00:00');
        $this->recordHandover($driver, '300.00');

        $after = $this->statement($driver, 2026, 9);

        // September's own figures are what they were; only the current
        // balances moved.
        $this->assertSame('300.00', $after->closing->companyReceivable);
        $this->assertSame('0.00', $after->current->companyReceivable);
        $this->assertSame('0.00', $after->handoversTotal());
    }

    // ── What a statement reports ───────────────────────────────────────────

    public function test_each_trip_line_carries_its_own_commission_snapshot(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-10-04 09:00:00');
        $this->configureCommission('10.00');
        $first = $this->confirmedBooking($driver, '100.00');
        $this->complete($first);

        // The rate changes part-way through the month; each line keeps the
        // percentage it was completed at.
        Carbon::setTestNow('2026-10-20 09:00:00');
        $this->configureCommission('25.00');
        $second = $this->confirmedBooking($driver, '100.00');
        $this->complete($second);

        $lines = $this->statement($driver, 2026, 10)->tripLines();

        $this->assertCount(2, $lines);
        $this->assertSame('10.00', $lines[0]['commission_percentage']);
        $this->assertSame('10.00', $lines[0]['commission_amount']);
        $this->assertSame('25.00', $lines[1]['commission_percentage']);
        $this->assertSame('25.00', $lines[1]['commission_amount']);
        $this->assertSame('35.00', $this->statement($driver, 2026, 10)->earnedCommissions());
    }

    public function test_the_statement_reports_every_component_separately(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-10-06 09:00:00');
        $booking = $this->confirmedBooking($driver, '1000.00');
        $this->complete($booking);
        $collection = $this->recordCollection($booking->refresh());
        $this->recordHandover($driver, '600.00');
        $this->recordRefund($collection->refresh(), '100.00');
        $this->applyOffset($driver, '150.00');
        $this->payCommission($driver, '50.00');

        $statement = $this->statement($driver, 2026, 10);

        $this->assertSame('1000.00', $statement->completedRevenue());
        $this->assertSame('200.00', $statement->earnedCommissions());
        $this->assertSame('1000.00', $statement->collectionsTotal());
        $this->assertSame('600.00', $statement->handoversTotal());
        $this->assertSame('100.00', $statement->driverFundedRefundsTotal());
        $this->assertSame('150.00', $statement->offsetsTotal());
        $this->assertSame('50.00', $statement->commissionPaymentsTotal());

        // 1000 − 600 − 100 − 150 = 150 owed; 200 − 50 − 150 = 0 payable.
        $this->assertSame('150.00', $statement->closing->companyReceivable);
        $this->assertSame('0.00', $statement->closing->driverPayable);
        $this->assertSame('150.00', $statement->closing->netSettlement());
        $this->assertTrue($statement->reconciles());
    }

    public function test_the_net_figure_names_its_direction(): void
    {
        $owing = Driver::factory()->create();
        Carbon::setTestNow('2026-10-06 09:00:00');
        $booking = $this->confirmedBooking($owing, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        $this->assertSame('driver_owes_company', $this->statement($owing, 2026, 10)->netDirection());

        // A driver who earned commission but collected nothing is owed money.
        $owed = Driver::factory()->create();
        $this->complete($this->confirmedBooking($owed, '500.00'));

        $this->assertSame('company_owes_driver', $this->statement($owed, 2026, 10)->netDirection());

        $balanced = Driver::factory()->create();
        $this->assertSame('balanced', $this->statement($balanced, 2026, 10)->netDirection());
    }

    public function test_the_statement_highlights_completed_trips_with_no_collection(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-10-06 09:00:00');
        $collected = $this->confirmedBooking($driver, '100.00');
        $this->complete($collected);
        $this->recordCollection($collected->refresh());

        $uncollected = $this->confirmedBooking($driver, '200.00');
        $this->complete($uncollected);

        $statement = $this->statement($driver, 2026, 10);

        $this->assertCount(1, $statement->bookingsAwaitingCollection);
        $this->assertSame($uncollected->getKey(), $statement->bookingsAwaitingCollection->first()->getKey());
    }

    public function test_a_handover_reversal_is_netted_in_the_month_it_was_posted(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-10 09:00:00');
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());
        $handover = $this->recordHandover($driver, '500.00');

        // The correction happens in October and is October's, so September's
        // closed figures do not change retroactively.
        Carbon::setTestNow('2026-10-02 09:00:00');
        $this->reverseHandover($handover);

        $september = $this->statement($driver, 2026, 9);
        $october = $this->statement($driver, 2026, 10);

        $this->assertSame('500.00', $september->handoversTotal());
        $this->assertSame('0.00', $september->closing->companyReceivable);
        $this->assertSame('-500.00', $october->handoversTotal());
        $this->assertSame('500.00', $october->closing->companyReceivable);
    }

    public function test_an_empty_month_reports_zeroes_and_still_carries_the_balance(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-10 09:00:00');
        $booking = $this->confirmedBooking($driver, '250.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        Carbon::setTestNow('2026-11-10 09:00:00');
        $november = $this->statement($driver, 2026, 11);

        $this->assertCount(0, $november->completedBookings);
        $this->assertSame('0.00', $november->collectionsTotal());
        $this->assertSame('0.00', $november->handoversTotal());
        $this->assertSame('250.00', $november->opening->companyReceivable);
        $this->assertSame('250.00', $november->closing->companyReceivable);
        $this->assertSame('50.00', $november->closing->driverPayable);
    }

    // ── Statement rows ─────────────────────────────────────────────────────

    public function test_a_period_resolves_to_one_statement_row(): void
    {
        $driver = Driver::factory()->create();

        $first = DriverMonthlyStatement::forPeriod($driver, 2026, 10);
        $second = DriverMonthlyStatement::forPeriod($driver, 2026, 10);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, DriverMonthlyStatement::query()->count());
    }

    public function test_a_statement_period_spans_the_whole_month_in_application_time(): void
    {
        $driver = Driver::factory()->create();
        $statement = DriverMonthlyStatement::forPeriod($driver, 2026, 2);

        $this->assertSame('2026-02-01 00:00:00', $statement->periodStart()->toDateTimeString());
        $this->assertSame('2026-02-28 23:59:59', $statement->periodEnd()->toDateTimeString());
    }

    public function test_the_period_picker_offers_every_month_with_activity(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-08-10 09:00:00');
        $booking = $this->confirmedBooking($driver, '100.00');
        $this->complete($booking);

        Carbon::setTestNow('2026-10-04 09:00:00');
        $this->recordCollection($booking->refresh());

        Carbon::setTestNow('2026-11-01 09:00:00');
        $periods = app(DriverStatementBuilder::class)->availablePeriods($driver);

        $labels = array_map(fn (array $period): string => $period['year'].'-'.$period['month'], $periods);

        // Newest first, the current month included, and nothing duplicated.
        $this->assertSame(['2026-11', '2026-10', '2026-8'], $labels);
    }

    public function test_statement_figures_are_decimal_strings_not_floats(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-10-06 09:00:00');
        // Three trips whose commissions each round, so a float sum would
        // drift away from the stored snapshots.
        foreach (['33.33', '66.67', '0.01'] as $fare) {
            $this->complete($this->confirmedBooking($driver, $fare));
        }

        $statement = $this->statement($driver, 2026, 10);

        $this->assertSame('100.01', $statement->completedRevenue());
        $this->assertSame('20.00', $statement->earnedCommissions());
        $this->assertSame(
            $statement->earnedCommissions(),
            Money::add(...array_column($statement->tripLines(), 'commission_amount')),
        );
    }

    private function statement(Driver $driver, int $year, int $month): DriverMonthlyStatementData
    {
        return app(DriverStatementBuilder::class)->build($driver->refresh(), $year, $month);
    }
}
