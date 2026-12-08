<?php

namespace Tests\Feature;

use App\Filament\Resources\DriverResource\Pages\ViewDriver;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Widgets\FinancialOverview;
use App\Filament\Widgets\ReconciliationOverview;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\JourneyBooking;
use App\Models\JourneyCustomerCollection;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDashboardFinancials;
use App\Services\Transportation\DriverLedger;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class Batch4FinancialOverviewTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->journeyAdmin(), 'admin');
    }

    public function test_monetary_indicators_have_owner_labels_currency_order_and_separate_reconciliation(): void
    {
        $this->actingAs($this->adminWith('journey_bookings.view', 'journey_departures.view', 'journey_bookings.view_financials', 'drivers.view', 'driver_settlements.view'), 'admin');
        foreach (['en', 'ar'] as $locale) {
            app()->setLocale($locale);
            $widget = Livewire::test(FinancialOverview::class)->assertOk()
                ->assertSeeInOrder([
                    __('operations.customer_balances'), __('operations.driver_cash'),
                    __('operations.transportation_payable'), __('operations.guide_payable'),
                ])->assertDontSee(__('operations.reconciliation'));
            $this->assertSame(['default' => 1, '@lg' => 2], $widget->instance()->getSectionContentComponent()->getColumns());
            Livewire::test(ReconciliationOverview::class)->assertOk()
                ->assertSee(__('operations.reconciliation'))->assertDontSee(__('operations.customer_balances'));
        }
        $this->assertSame('Company receivables from drivers — USD', __('operations.driver_cash', locale: 'en'));
        $this->assertSame('مستحقات الشركة لدى السائقين — دولار', __('operations.driver_cash', locale: 'ar'));
    }

    public function test_reconciliation_remains_hidden_from_operational_and_driver_only_financial_readers(): void
    {
        foreach ([['journey_departures.view'], ['drivers.view', 'driver_settlements.view']] as $permissions) {
            $this->actingAs($this->journeyAdmin($permissions), 'admin');
            Livewire::test(ReconciliationOverview::class)->assertForbidden();
        }
    }

    public function test_customer_totals_use_agreements_and_partial_collections_excluding_unconfirmed_cancelled_and_unknown_agreements(): void
    {
        $partial = JourneyBooking::factory()->create(['status' => 'confirmed', 'original_price_amount' => '999', 'final_price_amount' => '200']);
        JourneyCustomerCollection::factory()->receivedByCompany()->create(['journey_booking_id' => $partial->id, 'amount' => '50']);
        $unpaid = JourneyBooking::factory()->create(['status' => 'completed', 'final_price_amount' => '100']);
        $paid = JourneyBooking::factory()->create(['status' => 'confirmed', 'final_price_amount' => '100']);
        JourneyCustomerCollection::factory()->receivedByCompany()->create(['journey_booking_id' => $paid->id, 'amount' => '100']);
        $overpaid = JourneyBooking::factory()->create(['status' => 'completed', 'final_price_amount' => '50']);
        JourneyCustomerCollection::factory()->receivedByCompany()->create(['journey_booking_id' => $overpaid->id, 'amount' => '75']);
        $unknown = JourneyBooking::factory()->create(['status' => 'confirmed', 'final_price_amount' => null]);
        $cancelled = JourneyBooking::factory()->create(['status' => 'cancelled', 'final_price_amount' => '900']);
        $pending = JourneyBooking::factory()->create(['final_price_amount' => '500']);
        $totals = app(JourneyDashboardFinancials::class)->customers();
        $this->assertSame('250.00', $totals['outstanding']);
        $this->assertSame(1, $totals['unknown']);
        $this->assertEqualsCanonicalizing([$partial->id, $unpaid->id], $totals['ids']);
        $this->assertSame('150.00', $partial->fresh()->outstandingCustomerAmount());
        Livewire::test(ListJourneyBookings::class)->filterTable('outstanding_customers')
            ->assertCanSeeTableRecords([$partial, $unpaid])->assertCanNotSeeTableRecords([$paid, $overpaid, $unknown, $cancelled, $pending]);
    }

    public function test_customer_filter_and_total_refresh_after_a_collection_in_the_same_request(): void
    {
        $booking = JourneyBooking::factory()->create(['status' => 'confirmed', 'final_price_amount' => '100']);
        $financials = app(JourneyDashboardFinancials::class);
        $this->assertSame('100.00', $financials->customers()['outstanding']);
        JourneyCustomerCollection::factory()->receivedByCompany()->create(['journey_booking_id' => $booking->id, 'amount' => '100']);
        $this->assertSame('0.00', $financials->customers()['outstanding']);
        $this->assertSame([], $financials->customers()['ids']);
    }

    public function test_global_ledger_equals_receiving_drivers_and_earned_obligations_without_future_agreements_or_handed_over_cash(): void
    {
        $first = Driver::factory()->create();
        $second = Driver::factory()->create();
        $booking = JourneyBooking::factory()->create();
        JourneyCustomerCollection::factory()->create(['journey_booking_id' => $booking->id, 'driver_id' => $first->id, 'amount' => '200']);
        JourneyCustomerCollection::factory()->create(['journey_booking_id' => $booking->id, 'driver_id' => $second->id, 'amount' => '100']);
        JourneyCustomerCollection::factory()->receivedByCompany()->create(['journey_booking_id' => $booking->id, 'amount' => '90']);
        DriverCashHandover::factory()->forDriver($first)->amount('80')->create();
        DriverCashHandover::factory()->forDriver($second)->amount('100')->create();
        JourneyDeparture::factory()->create(['status' => 'completed', 'completed_driver_id' => $first->id, 'transportation_fee_earned_egp' => '8500']);
        JourneyDeparture::factory()->create(['status' => 'completed', 'completed_driver_id' => $second->id, 'transportation_fee_earned_egp' => '2000', 'transportation_fee_paid_egp' => '2000', 'transportation_fee_paid_at' => now()]);
        JourneyDeparture::factory()->create(['driver_id' => $first->id, 'agreed_transportation_fee_egp' => '9000']);
        $ledger = app(DriverLedger::class);
        $total = $ledger->balances(null);
        $this->assertSame('120.00', $total->companyReceivable);
        $this->assertSame('0.00', $total->driverPayable);
        $this->assertSame('8500.00', $total->journeyTransportationPayableEgp);
        $this->assertSame('10500.00', $total->components['journey_transportation_earned_egp']);
        $this->assertSame('2000.00', $total->components['journey_transportation_paid_egp']);
        $this->assertSame('120.00', $ledger->balances($first)->companyReceivable);
        $this->assertSame('0.00', $ledger->balances($second)->companyReceivable);
    }

    public function test_guide_total_uses_applicability_and_full_unpaid_agreements_including_precompletion(): void
    {
        $journey = $this->publishedJourney();
        $unpaid = JourneyDeparture::factory()->for($journey)->crewed('8500', '1200')->create();
        JourneyDeparture::factory()->for($journey)->crewed('8500', '300')->create(['status' => 'completed']);
        JourneyDeparture::factory()->for($journey)->crewed('8500', '1200')->create(['tour_guide_paid_at' => now(), 'tour_guide_paid_egp' => '1200']);
        JourneyDeparture::factory()->for($journey)->crewed('8500', '1200')->create(['status' => 'cancelled']);
        $withoutGuide = $this->publishedJourney();
        JourneyDeparture::factory()->for($withoutGuide)->crewed('8500', '500')->create();
        $withoutGuide->forceFill(['guide_service_item_key' => null])->save();
        $this->assertSame('1500.00', app(JourneyDashboardFinancials::class)->guides());
        $this->assertContains($unpaid->id, app(JourneyDashboardFinancials::class)->guideObligations()['ids']);
    }

    public function test_financial_widget_direct_mount_does_not_expose_data_to_an_operational_admin(): void
    {
        $this->actingAs($this->adminWith('journey_bookings.view', 'journey_departures.view', 'drivers.view'), 'admin');
        $this->assertFalse(FinancialOverview::canView());
        Livewire::test(FinancialOverview::class)->assertForbidden();
        $driver = Driver::factory()->create();
        Livewire::test(ViewDriver::class, ['record' => $driver->id])->assertOk()
            ->assertDontSee(__('operations.journey_transportation_egp'));
    }

    public function test_authorized_driver_detail_shows_separate_egp_obligations_and_existing_usd_account(): void
    {
        $this->actingAs($this->adminWith('drivers.view', 'driver_settlements.view'), 'admin');
        $driver = Driver::factory()->create();
        JourneyDeparture::factory()->create(['status' => 'completed', 'completed_driver_id' => $driver->id, 'transportation_fee_earned_egp' => '8500']);
        Livewire::test(ViewDriver::class, ['record' => $driver->id])->assertOk()
            ->assertSee(__('operations.journey_transportation_egp'))->assertSee('8,500.00');
    }
}
