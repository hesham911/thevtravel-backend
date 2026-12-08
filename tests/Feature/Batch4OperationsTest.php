<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\JourneyDepartureResource\Pages\ListJourneyDepartures;
use App\Filament\Widgets\FinancialOverview;
use App\Filament\Widgets\OperationalOverview;
use App\Filament\Widgets\UpcomingDepartures;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Services\Journeys\JourneyOperationalQueries;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class Batch4OperationsTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        JourneyDepartureWorkspace::flush();
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(0, 5));
        $this->actingAs($this->journeyAdmin(), 'admin');
    }

    public function test_confirmation_queue_and_filter_include_pending_and_in_review_only(): void
    {
        $bookings = collect(JourneyBookingStatus::cases())->map(fn ($status) => JourneyBooking::factory()->create(['status' => $status]));
        $matching = JourneyOperationalQueries::pending(JourneyBooking::query())->get();
        $this->assertEqualsCanonicalizing($bookings->take(2)->pluck('id')->all(), $matching->modelKeys());
        Livewire::test(ListJourneyBookings::class)->filterTable('pending_confirmation')
            ->assertCanSeeTableRecords($matching)->assertCanNotSeeTableRecords($bookings->slice(2));
    }

    public function test_awaiting_departure_includes_overdue_and_excludes_assigned_or_ineligible_bookings(): void
    {
        $eligible = JourneyBooking::factory()->create([
            'status' => 'confirmed', 'booking_type' => 'private', 'adults_count' => 2,
        ]);
        $overdue = JourneyBooking::factory()->create([
            'status' => 'confirmed', 'booking_type' => 'group', 'adults_count' => 4,
            'travel_date' => now()->subDay(),
        ]);
        $assigned = JourneyBooking::factory()->onCrewedDeparture()->create([
            'status' => 'confirmed', 'booking_type' => 'private', 'adults_count' => 2,
        ]);
        $legacy = JourneyBooking::factory()->create(['status' => 'confirmed', 'booking_type' => null]);
        $invalid = JourneyBooking::factory()->create(['status' => 'confirmed', 'booking_type' => 'private', 'adults_count' => 4]);
        $pending = JourneyBooking::factory()->create(['booking_type' => 'private', 'adults_count' => 2]);
        $matching = JourneyOperationalQueries::awaitingDeparture(JourneyBooking::query())->get();
        $this->assertEqualsCanonicalizing([$eligible->id, $overdue->id], $matching->modelKeys());
        Livewire::test(ListJourneyBookings::class)->filterTable('awaiting_departure')
            ->assertCanSeeTableRecords([$eligible, $overdue])->assertCanNotSeeTableRecords([$assigned, $legacy, $invalid, $pending]);
        Livewire::test(ListJourneyBookings::class)->filterTable('overdue_unassigned')
            ->assertCanSeeTableRecords([$overdue])->assertCanNotSeeTableRecords([$eligible]);
    }

    public function test_today_and_tomorrow_use_business_dates_with_completed_operations_distinguished_from_cancelled(): void
    {
        $yesterday = JourneyDeparture::factory()->on(now()->subDay()->toDateString())->create();
        $today = JourneyDeparture::factory()->on(now()->toDateString())->create();
        $completed = JourneyDeparture::factory()->on(now()->toDateString())->create(['status' => 'completed']);
        $cancelled = JourneyDeparture::factory()->on(now()->toDateString())->create(['status' => 'cancelled']);
        $tomorrow = JourneyDeparture::factory()->on(now()->addDay()->toDateString())->create();
        $future = JourneyDeparture::factory()->on(now()->addDays(2)->toDateString())->create();
        $this->assertEqualsCanonicalizing([$today->id, $completed->id], JourneyOperationalQueries::today(JourneyDeparture::query())->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$today->id, $completed->id, $tomorrow->id], JourneyOperationalQueries::nextTwoDays(JourneyDeparture::query())->pluck('id')->all());
        Livewire::test(ListJourneyDepartures::class)->filterTable('today')
            ->assertCanSeeTableRecords([$today, $completed])->assertCanNotSeeTableRecords([$yesterday, $cancelled, $tomorrow, $future]);
    }

    public function test_preparation_filter_matches_authoritative_readiness_and_ignores_missing_actual_expenses(): void
    {
        $journey = $this->publishedJourney();
        $ready = JourneyDeparture::factory()->for($journey)->crewed('8500', '1200')->create();
        JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $ready->id,
            'status' => JourneyBookingStatus::Confirmed,
            'booking_type' => JourneyBookingType::Group,
            'adults_count' => 4,
        ]);
        $unready = JourneyDeparture::factory()->for($journey)->create();
        $completed = JourneyDeparture::factory()->for($journey)->create(['status' => 'completed']);
        $cancelled = JourneyDeparture::factory()->for($journey)->create(['status' => 'cancelled']);
        $this->assertTrue(app(JourneyDepartureWorkspace::class)->isReady($ready->fresh()));
        $this->assertFalse(app(JourneyDepartureWorkspace::class)->isReconciliationComplete($ready->fresh()));
        $query = app(JourneyOperationalQueries::class)->needingPreparation(JourneyDeparture::query());
        $this->assertSame([$unready->id], $query->pluck('id')->all());
        Livewire::test(ListJourneyDepartures::class)->filterTable('preparation')
            ->assertCanSeeTableRecords([$unready])->assertCanNotSeeTableRecords([$ready, $completed, $cancelled]);
        $this->assertContains($completed->id, app(JourneyOperationalQueries::class)->unresolvedExpenses(JourneyDeparture::query(), true)->pluck('id')->all());
    }

    public function test_reconciliation_filter_preserves_zero_not_incurred_pending_and_conditional_guide_semantics(): void
    {
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->crewed('8500', '1200')->create();
        JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->id, 'status' => 'confirmed',
            'booking_type' => 'group', 'adults_count' => 4,
        ]);
        $this->confirmNothingFurtherWasIncurred($departure);
        $this->assertTrue(app(JourneyDepartureWorkspace::class)->isReconciliationComplete($departure->fresh()));
        $expense = $departure->expenses()->firstOrFail();
        $expense->forceFill(['status' => ActualExpenseStatus::Incurred, 'amount_egp' => '0.00'])->save();
        $this->assertTrue(app(JourneyDepartureWorkspace::class)->isReconciliationComplete($departure->fresh()));
        $expense->forceFill(['status' => ActualExpenseStatus::Pending, 'amount_egp' => null])->save();
        $this->assertFalse(app(JourneyDepartureWorkspace::class)->isReconciliationComplete($departure->fresh()));
        $this->assertTrue(app(JourneyDepartureWorkspace::class)->isReady($departure->fresh()));
        $ids = app(JourneyOperationalQueries::class)->unresolvedExpenses(JourneyDeparture::query())->pluck('id')->all();
        $this->assertSame([$departure->id], $ids);
        Livewire::test(ListJourneyDepartures::class)->filterTable('unresolved_expenses')
            ->assertCanSeeTableRecords([$departure]);
    }

    public function test_unauthorized_crafted_expense_filter_does_not_select_a_financial_subset(): void
    {
        $departure = JourneyDeparture::factory()->create();
        $this->actingAs($this->adminWith('journey_departures.view'), 'admin');
        Livewire::test(ListJourneyDepartures::class)
            ->set('tableFilters.reconciliation.isActive', true)
            ->assertCanSeeTableRecords([$departure])
            ->assertTableColumnHidden('unresolved_expense_count');
    }

    public function test_empty_upcoming_state_and_content_manager_do_not_invent_operational_or_financial_data(): void
    {
        Livewire::test(UpcomingDepartures::class)
            ->assertOk()->assertSee(__('operations.no_upcoming'));
        $contentManager = Admin::factory()->create([
            'type' => AdminType::Admin,
            'status' => AccountStatus::Active,
        ]);
        $contentManager->assignRole('content_manager');
        $this->actingAs($contentManager, 'admin');
        $this->assertFalse(OperationalOverview::canView());
        $this->assertFalse(FinancialOverview::canView());
        Livewire::test(UpcomingDepartures::class)->assertForbidden();
    }

    public function test_operational_widget_snapshot_does_not_serialize_financial_record_attributes(): void
    {
        $this->actingAs($this->adminWith('journey_departures.view'), 'admin');
        JourneyDeparture::factory()->on(now()->toDateString())->create(['agreed_transportation_fee_egp' => '98765.43']);
        $widget = Livewire::test(UpcomingDepartures::class)->assertOk()->assertDontSee('98765.43');
        $snapshot = json_encode($widget->snapshot, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('agreed_transportation_fee_egp', $snapshot);
        $this->assertStringNotContainsString('98765.43', $snapshot);
    }

    public function test_preparation_filter_refreshes_after_assignment_in_the_same_request(): void
    {
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->crewed('8500', '1200')->create();
        $driverId = $departure->driver_id;
        $departure->forceFill(['driver_id' => null])->save();
        JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->id, 'status' => 'confirmed',
            'booking_type' => 'group', 'adults_count' => 4,
        ]);
        $queries = app(JourneyOperationalQueries::class);
        $this->assertSame([$departure->id], $queries->needingPreparation(JourneyDeparture::query())->pluck('id')->all());
        $departure->forceFill(['driver_id' => $driverId])->save();
        $this->assertSame([], $queries->needingPreparation(JourneyDeparture::query())->pluck('id')->all());
    }

    public function test_departure_default_columns_prioritize_readiness_and_preserve_secondary_columns(): void
    {
        $page = Livewire::test(ListJourneyDepartures::class)->assertOk();
        foreach (['reference', 'journey.slug', 'departure_date', 'status', 'passengers', 'driver.name', 'readiness'] as $column) {
            $page->assertTableColumnVisible($column);
        }
        foreach (['vehicle', 'bookings_count', 'tourGuide.name', 'unresolved_expense_count', 'needs_review_at'] as $column) {
            $page->assertTableColumnExists($column);
            $this->assertTrue($page->instance()->getTable()->getColumn($column)->isToggledHiddenByDefault());
        }
    }

    public function test_operational_admin_cannot_activate_financial_filters_or_see_expense_counts(): void
    {
        $this->actingAs($this->adminWith('journey_departures.view'), 'admin');
        Livewire::test(ListJourneyDepartures::class)
            ->assertTableColumnHidden('unresolved_expense_count')
            ->assertDontSee(__('operations.reconciliation'));
    }
}
