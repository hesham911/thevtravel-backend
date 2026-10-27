<?php

namespace Tests\Feature\Transportation;

use App\Actions\Transportation\CancelTransportationBooking;
use App\Actions\Transportation\UpdateTransportationCommissionSettings;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationSetting;
use App\Support\Transportation\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

/**
 * The global commission percentage and the snapshot taken when a trip is
 * completed.
 *
 * The invariant worth the most here is that history does not move: a
 * completed booking's earning is whatever the rate was at the moment it was
 * completed, and no later change to the setting may alter it.
 */
class TransportationCommissionTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPermissions();
    }

    // ── Configuration ──────────────────────────────────────────────────────

    public function test_no_commission_percentage_is_configured_out_of_the_box(): void
    {
        // The migration seeds the row with a null percentage on purpose: no
        // business rate is invented, and nothing is reset on deployment.
        $this->assertNull(TransportationSetting::commissionPercentage());
        $this->assertFalse(TransportationSetting::isCommissionConfigured());
    }

    public function test_an_authorized_admin_sets_the_global_percentage(): void
    {
        $admin = $this->financeAdmin();

        $setting = app(UpdateTransportationCommissionSettings::class)->handle($admin, '17.50');

        $this->assertSame('17.50', Money::parse($setting->driver_commission_percentage));
        $this->assertSame($admin->getKey(), $setting->updated_by_admin_id);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'transportation_settings.commission_updated',
            'causer_id' => $admin->getKey(),
        ]);
    }

    public function test_the_percentage_must_be_between_zero_and_one_hundred(): void
    {
        $admin = $this->financeAdmin();

        foreach (['-1', '100.01', '250'] as $percentage) {
            try {
                app(UpdateTransportationCommissionSettings::class)->handle($admin, $percentage);
                $this->fail("A percentage of {$percentage} should have been refused.");
            } catch (TransportationFinanceException $exception) {
                $this->assertSame(
                    __('admin.transportation_finance.error_commission_out_of_range'),
                    $exception->getMessage(),
                );
            }
        }

        // The boundaries themselves are allowed.
        app(UpdateTransportationCommissionSettings::class)->handle($admin, '0');
        $this->assertSame('0.00', TransportationSetting::commissionPercentage());

        app(UpdateTransportationCommissionSettings::class)->handle($admin, '100');
        $this->assertSame('100.00', TransportationSetting::commissionPercentage());
    }

    public function test_the_percentage_can_be_cleared_back_to_unconfigured(): void
    {
        $admin = $this->financeAdmin();
        app(UpdateTransportationCommissionSettings::class)->handle($admin, '10.00');

        app(UpdateTransportationCommissionSettings::class)->handle($admin, null);

        $this->assertFalse(TransportationSetting::isCommissionConfigured());
    }

    public function test_changing_the_percentage_needs_the_settings_permission(): void
    {
        $readOnly = $this->adminWith('transportation_settings.view');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_unauthorized'));

        app(UpdateTransportationCommissionSettings::class)->handle($readOnly, '10.00');
    }

    public function test_the_booking_permission_family_does_not_grant_the_financial_settings(): void
    {
        $dispatcher = $this->adminWith(
            'transportation_bookings.view',
            'transportation_bookings.confirm',
            'transportation_bookings.complete',
            'drivers.view',
        );

        $this->assertFalse($dispatcher->can('update', TransportationSetting::class));
    }

    // ── Snapshot on completion ─────────────────────────────────────────────

    public function test_completing_a_trip_snapshots_the_percentage_and_the_amount(): void
    {
        $this->configureCommission('20.00');
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '250.00');

        $this->complete($booking);
        $booking->refresh();

        $this->assertSame(TransportationBookingStatus::Completed, $booking->status);
        $this->assertSame('20.00', Money::parse($booking->driver_commission_percentage));
        $this->assertSame('50.00', Money::parse($booking->driver_commission_amount_usd));
        // The driver who ran the trip is frozen alongside the earning.
        $this->assertSame($driver->getKey(), $booking->completed_driver_id);
    }

    public function test_commission_is_rounded_half_up_to_cents(): void
    {
        $this->configureCommission('12.50');
        $driver = Driver::factory()->create();
        // 45.55 × 12.5% = 5.69375, which rounds to 5.69.
        $booking = $this->confirmedBooking($driver, '45.55');

        $this->complete($booking);

        $this->assertSame('5.69', Money::parse($booking->refresh()->driver_commission_amount_usd));
    }

    public function test_commission_is_calculated_without_floating_point_drift(): void
    {
        $this->configureCommission('33.33');
        $driver = Driver::factory()->create();

        // Ten identical trips whose commissions would drift if summed as
        // floats; the ledger total has to be exactly ten times the snapshot.
        foreach (range(1, 10) as $ignored) {
            $this->complete($this->confirmedBooking($driver, '0.10'));
        }

        $this->assertSame('0.03', Money::parse($driver->completedBookings()->first()->driver_commission_amount_usd));
        $this->assertSame('0.30', $this->ledger()->earnedCommissionsTotal($driver));
    }

    public function test_completion_fails_when_no_commission_percentage_is_configured(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');

        try {
            $this->complete($booking);
            $this->fail('Completion should have been refused with no rate configured.');
        } catch (TransportationFinanceException $exception) {
            $this->assertSame(
                __('admin.transportation_finance.error_commission_not_configured'),
                $exception->getMessage(),
            );
        }

        // Nothing was written: not the status, and certainly not a 0% earning.
        $booking->refresh();
        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->status);
        $this->assertNull($booking->completed_at);
        $this->assertNull($booking->driver_commission_percentage);
        $this->assertNull($booking->driver_commission_amount_usd);
    }

    public function test_a_missing_rate_is_never_treated_as_zero_percent(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');

        try {
            $this->complete($booking);
        } catch (TransportationFinanceException) {
            // Expected.
        }

        $this->assertSame('0.00', $this->ledger()->earnedCommissionsTotal($driver));
        $this->assertSame(0, $driver->completedBookings()->count());
    }

    // ── History does not move ──────────────────────────────────────────────

    public function test_changing_the_rate_affects_future_completions_only(): void
    {
        $admin = $this->financeAdmin();
        $driver = Driver::factory()->create();

        $this->configureCommission('10.00');
        $first = $this->confirmedBooking($driver, '100.00');
        $this->complete($first);

        app(UpdateTransportationCommissionSettings::class)->handle($admin, '30.00');
        $second = $this->confirmedBooking($driver, '100.00');
        $this->complete($second);

        $this->assertSame('10.00', Money::parse($first->refresh()->driver_commission_percentage));
        $this->assertSame('10.00', Money::parse($first->driver_commission_amount_usd));
        $this->assertSame('30.00', Money::parse($second->refresh()->driver_commission_percentage));
        $this->assertSame('30.00', Money::parse($second->driver_commission_amount_usd));
        $this->assertSame('40.00', $this->ledger()->earnedCommissionsTotal($driver));
    }

    public function test_clearing_the_rate_does_not_erase_earnings_already_snapshotted(): void
    {
        $admin = $this->financeAdmin();
        $driver = Driver::factory()->create();
        $this->configureCommission('25.00');
        $booking = $this->confirmedBooking($driver, '80.00');
        $this->complete($booking);

        app(UpdateTransportationCommissionSettings::class)->handle($admin, null);

        $this->assertSame('20.00', Money::parse($booking->refresh()->driver_commission_amount_usd));
        $this->assertSame('20.00', $this->ledger()->earnedCommissionsTotal($driver));
    }

    // ── Cancellation and duplication ───────────────────────────────────────

    public function test_a_cancelled_booking_never_earns_a_commission(): void
    {
        $this->configureCommission('20.00');
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '500.00');

        app(CancelTransportationBooking::class)
            ->handle($booking, $this->financeAdmin(), 'Customer changed plans.');

        $booking->refresh();
        $this->assertNull($booking->driver_commission_amount_usd);
        $this->assertNull($booking->completed_driver_id);
        $this->assertSame('0.00', $this->ledger()->earnedCommissionsTotal($driver));
    }

    public function test_re_completing_a_booking_cannot_double_the_earning(): void
    {
        $this->configureCommission('20.00');
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '300.00');
        $this->complete($booking);

        $this->assertSame('60.00', $this->ledger()->earnedCommissionsTotal($driver));

        try {
            $this->complete($booking->refresh());
            $this->fail('A completed booking should not be completable again.');
        } catch (TransportationBookingException) {
            // Completed is terminal; the transition is refused before any
            // money is touched.
        }

        $this->assertSame('60.00', $this->ledger()->earnedCommissionsTotal($driver));
        $this->assertSame('60.00', Money::parse($booking->refresh()->driver_commission_amount_usd));
    }

    public function test_commission_is_earned_only_by_the_driver_who_ran_the_trip(): void
    {
        $this->configureCommission('20.00');
        $assigned = Driver::factory()->create();
        $other = Driver::factory()->create();
        $booking = $this->confirmedBooking($assigned, '400.00');
        $this->complete($booking);

        // Reassigning the booking afterwards is refused for a completed
        // booking, but even reading the ledger for the other driver must
        // find nothing: earnings follow completed_driver_id.
        $this->assertSame('80.00', $this->ledger()->earnedCommissionsTotal($assigned));
        $this->assertSame('0.00', $this->ledger()->earnedCommissionsTotal($other));
    }

    public function test_completion_still_requires_a_price_before_a_commission_can_be_taken(): void
    {
        $this->configureCommission('20.00');
        $driver = Driver::factory()->create();
        // A booking moved to confirmed without a price is not a state the
        // confirm action allows, so it is built directly to check the guard.
        $booking = $this->confirmedBooking($driver, '100.00');
        $booking->forceFill(['confirmed_price_usd' => null])->save();

        $this->expectException(TransportationBookingException::class);

        $this->complete($booking->refresh());
    }

    public function test_an_admin_without_the_complete_permission_cannot_create_an_earning(): void
    {
        // Completion authorization itself lives on the booking policy and is
        // enforced by the dashboard action; this checks the policy answer the
        // panel relies on.
        $this->configureCommission('20.00');
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $viewer = $this->adminWith('transportation_bookings.view');

        $this->assertFalse($viewer->can('complete', $booking));
    }

    public function test_the_super_admin_role_receives_the_new_financial_permissions(): void
    {
        $superAdmin = Admin::factory()->create();
        $superAdmin->assignRole('super_admin');

        foreach ([
            'transportation_settings.view',
            'transportation_settings.update',
            'transportation_collections.view',
            'transportation_collections.create',
            'transportation_collections.refund',
            'driver_settlements.view',
            'driver_settlements.handover',
            'driver_settlements.settle',
            'driver_settlements.reverse',
            'driver_settlements.close',
        ] as $permission) {
            $this->assertTrue(
                $superAdmin->hasPermissionTo($permission),
                "The super admin should hold {$permission}.",
            );
        }
    }
}
