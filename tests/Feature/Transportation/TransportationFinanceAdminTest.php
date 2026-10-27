<?php

namespace Tests\Feature\Transportation;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\Transportation\DriverStatementStatus;
use App\Filament\Pages\TransportationSettingsPage;
use App\Filament\Resources\DriverResource;
use App\Filament\Resources\DriverResource\Pages\DriverMonthlyStatements;
use App\Filament\Resources\TransportationBookingResource;
use App\Filament\Resources\TransportationBookingResource\Pages\ViewTransportationBooking;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Models\TransportationBooking;
use App\Models\TransportationCustomerCollection;
use App\Models\TransportationSetting;
use App\Support\Transportation\Money;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

/**
 * The financial screens in the admin panel.
 *
 * What matters here is that the dashboard reaches the domain rules rather
 * than bypassing them, that each permission really gates its button, and
 * that nothing financial is reachable from outside the panel at all. The
 * accounting itself is covered by the ledger tests.
 */
class TransportationFinanceAdminTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPermissions();
        $this->configureCommission('20.00');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    // ── Commission settings page ───────────────────────────────────────────

    public function test_the_settings_page_needs_the_transportation_settings_permission(): void
    {
        $this->actingAs($this->adminWith('transportation_bookings.view', 'drivers.view'), 'admin');
        $this->assertFalse(TransportationSettingsPage::canAccess());

        $this->actingAs($this->adminWith('transportation_settings.view'), 'admin');
        $this->assertTrue(TransportationSettingsPage::canAccess());
    }

    public function test_an_admin_sets_the_commission_percentage_through_the_page(): void
    {
        $admin = $this->adminWith('transportation_settings.view', 'transportation_settings.update');

        Livewire::actingAs($admin, 'admin')
            ->test(TransportationSettingsPage::class)
            ->assertOk()
            ->fillForm(['driver_commission_percentage' => '15.00'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('15.00', TransportationSetting::commissionPercentage());
    }

    public function test_a_read_only_admin_cannot_save_the_commission_percentage(): void
    {
        $viewer = $this->adminWith('transportation_settings.view');
        $this->configureCommission('20.00');

        Livewire::actingAs($viewer, 'admin')
            ->test(TransportationSettingsPage::class)
            ->assertOk()
            ->call('save');

        // Unchanged: the page refuses, and the action would refuse too.
        $this->assertSame('20.00', TransportationSetting::commissionPercentage());
    }

    public function test_the_page_reports_when_no_percentage_is_configured(): void
    {
        $this->configureCommission(null);
        $admin = $this->adminWith('transportation_settings.view');

        Livewire::actingAs($admin, 'admin')
            ->test(TransportationSettingsPage::class)
            ->assertOk()
            ->assertSee(__('admin.transportation_finance.commission_not_configured'));
    }

    // ── Booking screen ─────────────────────────────────────────────────────

    public function test_the_collection_action_records_a_collection_from_the_booking_page(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '140.00');
        $admin = $this->adminWith(
            'transportation_bookings.view',
            'transportation_collections.view',
            'transportation_collections.create',
        );

        Livewire::actingAs($admin, 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->getRouteKey()])
            ->assertOk()
            ->callAction('recordCustomerCollection', ['collected_at' => now()->toDateTimeString()]);

        $collection = $booking->refresh()->customerCollection;

        $this->assertNotNull($collection);
        $this->assertSame('140.00', Money::parse($collection->amount_usd));
        $this->assertSame($driver->getKey(), $collection->driver_id);
        $this->assertSame($admin->getKey(), $collection->recorded_by_admin_id);
    }

    public function test_the_collection_action_is_hidden_without_the_create_permission(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '140.00');
        $viewer = $this->adminWith('transportation_bookings.view', 'transportation_collections.view');

        Livewire::actingAs($viewer, 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('recordCustomerCollection');
    }

    public function test_a_hidden_button_is_not_the_only_protection(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '140.00');
        $viewer = $this->adminWith('transportation_bookings.view', 'transportation_collections.view');

        // Calling the action directly — what a crafted Livewire request
        // does — is refused, and nothing is written.
        Livewire::actingAs($viewer, 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->getRouteKey()])
            ->call('callMountedAction');

        $this->assertSame(0, TransportationCustomerCollection::query()->count());
        $this->assertFalse($viewer->can('create', TransportationCustomerCollection::class));
    }

    public function test_the_collection_action_disappears_once_a_collection_exists(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '140.00');
        $this->recordCollection($booking);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('recordCustomerCollection')
            ->assertActionVisible('recordCollectionRefund');
    }

    public function test_the_collection_action_is_hidden_on_a_cancelled_booking(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()
            ->confirmed(140.00)
            ->assignedTo($driver)
            ->cancelled()
            ->create();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('recordCustomerCollection');
    }

    public function test_the_refund_action_records_a_refund_from_the_booking_page(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '200.00');
        $collection = $this->recordCollection($booking);
        $admin = $this->adminWith(
            'transportation_bookings.view',
            'transportation_collections.view',
            'transportation_collections.refund',
        );

        Livewire::actingAs($admin, 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->refresh()->getRouteKey()])
            ->assertOk()
            ->callAction('recordCollectionRefund', [
                'amount_usd' => '50.00',
                'funded_by' => 'driver_cash',
                'refunded_at' => now()->toDateTimeString(),
                'notes' => 'Partial refund agreed on WhatsApp.',
            ]);

        $this->assertSame('50.00', Money::parse($collection->refresh()->refunds()->sum('amount_usd')));
        $this->assertBalances($driver, companyReceivable: '150.00', driverPayable: '0.00');
    }

    public function test_the_booking_page_shows_the_commission_snapshot_after_completion(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '250.00');
        $this->complete($booking);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->refresh()->getRouteKey()])
            ->assertOk()
            ->assertSee(__('admin.transportation.field_driver_commission_amount'))
            ->assertSee(__('admin.transportation_finance.collection_awaiting'));
    }

    public function test_the_booking_list_loads_with_the_collection_columns(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());
        $this->actingAs($this->superAdmin(), 'admin');

        $this->get(TransportationBookingResource::getUrl('index'))->assertOk();
    }

    // ── Driver screens ─────────────────────────────────────────────────────

    public function test_the_driver_page_shows_the_financial_summary_only_to_the_books(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        // Someone who may read the roster but not the books sees no money.
        $this->actingAs($this->adminWith('drivers.view'), 'admin');
        $this->get(DriverResource::getUrl('view', ['record' => $driver]))
            ->assertOk()
            ->assertDontSee(__('admin.transportation_finance.field_company_receivable'));

        $this->actingAs($this->adminWith('drivers.view', 'driver_settlements.view'), 'admin');
        $this->get(DriverResource::getUrl('view', ['record' => $driver]))
            ->assertOk()
            ->assertSee(__('admin.transportation_finance.field_company_receivable'));
    }

    public function test_a_handover_is_posted_from_the_statement_page(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());
        $admin = $this->adminWith('drivers.view', 'driver_settlements.view', 'driver_settlements.handover');

        Livewire::actingAs($admin, 'admin')
            ->test(DriverMonthlyStatements::class, ['record' => $driver->getRouteKey()])
            ->assertOk()
            ->callAction('recordCashHandover', [
                'amount_usd' => '300.00',
                'handed_over_at' => now()->toDateTimeString(),
                'reference' => 'ENV-9',
            ]);

        $this->assertSame(1, DriverCashHandover::query()->count());
        $this->assertBalances($driver, companyReceivable: '200.00', driverPayable: '100.00');
        // Posted during the month's review, so it is linked to the period.
        $this->assertNotNull(DriverCashHandover::query()->first()->driver_monthly_statement_id);
    }

    public function test_an_offset_and_a_closure_are_driven_from_the_statement_page(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());
        $admin = $this->adminWith(
            'drivers.view',
            'driver_settlements.view',
            'driver_settlements.settle',
            'driver_settlements.close',
        );

        $page = Livewire::actingAs($admin, 'admin')
            ->test(DriverMonthlyStatements::class, ['record' => $driver->getRouteKey()])
            ->assertOk()
            ->callAction('applySettlementOffset', [
                'amount_usd' => '100.00',
                'settled_at' => now()->toDateTimeString(),
            ]);

        $this->assertSame(1, DriverSettlementEntry::query()->count());
        $this->assertBalances($driver, companyReceivable: '400.00', driverPayable: '0.00');

        $page->callAction('closeStatement', ['notes' => 'Reviewed with the driver.']);

        $statement = DriverMonthlyStatement::query()->firstOrFail();
        $this->assertSame(DriverStatementStatus::Closed, $statement->status);
        // Closing settled nothing — the receivable is still outstanding.
        $this->assertBalances($driver, companyReceivable: '400.00', driverPayable: '0.00');
    }

    public function test_the_statement_page_hides_the_settlement_buttons_once_closed(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());
        $statement = DriverMonthlyStatement::forPeriod($driver, (int) now()->format('Y'), (int) now()->format('n'));
        $this->closeStatement($statement);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(DriverMonthlyStatements::class, ['record' => $driver->getRouteKey()])
            ->assertOk()
            ->assertActionHidden('recordCashHandover')
            ->assertActionHidden('applySettlementOffset')
            ->assertActionHidden('recordCommissionPayment')
            ->assertActionHidden('closeStatement')
            ->assertSee(__('admin.transportation_finance.statement_closed_notice'));
    }

    public function test_the_statement_page_needs_both_the_driver_and_the_settlement_permissions(): void
    {
        $driver = Driver::factory()->create();

        $this->actingAs($this->adminWith('drivers.view'), 'admin');
        $this->get(DriverResource::getUrl('statements', ['record' => $driver]))->assertForbidden();

        $this->actingAs($this->adminWith('driver_settlements.view'), 'admin');
        $this->get(DriverResource::getUrl('statements', ['record' => $driver]))->assertForbidden();

        $this->actingAs($this->adminWith('drivers.view', 'driver_settlements.view'), 'admin');
        $this->get(DriverResource::getUrl('statements', ['record' => $driver]))->assertOk();
    }

    public function test_the_statement_page_switches_period_and_keeps_months_apart(): void
    {
        $driver = Driver::factory()->create();

        Carbon::setTestNow('2026-09-12 09:00:00');
        $september = $this->confirmedBooking($driver, '300.00');
        $this->complete($september);
        $this->recordCollection($september->refresh());

        Carbon::setTestNow('2026-10-12 09:00:00');

        $page = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(DriverMonthlyStatements::class, ['record' => $driver->getRouteKey()])
            ->assertOk();

        // October: nothing of its own, but September's balance brought
        // forward.
        $this->assertSame('0.00', $page->instance()->statement()->collectionsTotal());
        $this->assertSame('300.00', $page->instance()->statement()->opening->companyReceivable);

        $page->call('selectPeriod', '2026-9');

        $this->assertSame('300.00', $page->instance()->statement()->collectionsTotal());
        $this->assertSame('0.00', $page->instance()->statement()->opening->companyReceivable);

        Carbon::setTestNow();
    }

    public function test_the_reversal_action_requires_the_reverse_permission(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '500.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());
        $handover = $this->recordHandover($driver, '100.00');

        $cashier = $this->adminWith('drivers.view', 'driver_settlements.view', 'driver_settlements.handover');
        $this->assertFalse($cashier->can('reverse', $handover));

        $reverser = $this->adminWith('drivers.view', 'driver_settlements.view', 'driver_settlements.reverse');
        $this->assertTrue($reverser->can('reverse', $handover));
    }

    // ── Isolation and preserved behaviour ──────────────────────────────────

    public function test_there_is_no_public_or_driver_facing_financial_api(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        // Nothing financial is routed outside the panel at all: no endpoint
        // mentions collections, handovers, settlements or statements.
        $financialRoutes = collect(app('router')->getRoutes()->getRoutes())
            ->map(fn ($route): string => (string) $route->uri())
            ->filter(fn (string $uri): bool => (bool) preg_match(
                '/collection|handover|settlement|statement|commission/i',
                $uri,
            ))
            ->reject(fn (string $uri): bool => str_starts_with($uri, 'drivers/')
                || str_starts_with($uri, 'transportation-settings'))
            ->values();

        $this->assertCount(0, $financialRoutes, 'Financial routes outside the panel: '.$financialRoutes->implode(', '));
    }

    public function test_the_guest_booking_endpoint_exposes_no_financial_fields(): void
    {
        $response = $this->postJson(route('public.transportation-bookings.store'), [
            'full_name' => 'Nadia Hassan',
            'phone_country_code' => '+20',
            'phone_number' => '1012345678',
            'pickup_location' => 'Cairo Airport',
            'dropoff_location' => 'Downtown hotel',
            'pickup_at' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'trip_type' => 'one_way',
            'adults_count' => 2,
        ]);

        $response->assertCreated();

        $payload = json_encode($response->json());

        foreach ([
            'commission',
            'collection',
            'handover',
            'receivable',
            'payable',
            'settlement',
        ] as $term) {
            $this->assertStringNotContainsStringIgnoringCase($term, (string) $payload);
        }
    }

    public function test_the_existing_lifecycle_actions_are_untouched(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->create();
        $admin = $this->adminWith(
            'transportation_bookings.view',
            'transportation_bookings.review',
            'transportation_bookings.confirm',
            'transportation_bookings.assign_driver',
            'transportation_bookings.complete',
            'transportation_bookings.cancel',
            'transportation_bookings.update',
        );

        Livewire::actingAs($admin, 'admin')
            ->test(ViewTransportationBooking::class, ['record' => $booking->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('review')
            ->assertActionVisible('confirm')
            ->assertActionVisible('assignDriver')
            ->assertActionVisible('cancel')
            ->assertActionVisible('editNotes')
            ->callAction('confirm', [
                'price_usd' => '175.00',
                'pickup_at' => $booking->pickup_at->toDateTimeString(),
            ]);

        $this->assertSame('175.00', Money::parse($booking->refresh()->confirmed_price_usd));
        $this->assertTrue($booking->refresh()->status->isFinal() === false);
        $this->assertSame(0, TransportationCustomerCollection::query()->count());
    }

    public function test_the_content_family_still_grants_no_access_to_the_financial_screens(): void
    {
        $driver = Driver::factory()->create();
        $editor = $this->adminWith('content.view', 'content.create', 'content.update', 'content.publish');
        $this->actingAs($editor, 'admin');

        $this->assertFalse(TransportationSettingsPage::canAccess());
        $this->assertFalse($editor->can('create', TransportationCustomerCollection::class));
        $this->assertFalse($editor->can('create', DriverCashHandover::class));
        $this->assertFalse($editor->can('create', DriverSettlementEntry::class));
        $this->assertFalse($editor->can('viewAny', DriverMonthlyStatement::class));
        $this->get(DriverResource::getUrl('statements', ['record' => $driver]))->assertForbidden();
        $this->get(route('filament.admin.pages.transportation-settings'))->assertForbidden();
    }

    public function test_a_driver_with_financial_history_can_never_be_deleted(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $this->complete($booking);
        $this->recordCollection($booking->refresh());

        $superAdmin = $this->superAdmin();

        $this->assertTrue($driver->hasFinancialHistory());
        $this->assertFalse($superAdmin->can('delete', $driver));
        $this->assertFalse($superAdmin->can('forceDelete', $driver));
    }
}
