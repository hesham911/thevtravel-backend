<?php

namespace Tests\Feature\Transportation\Concerns;

use App\Actions\Transportation\ApplyDriverSettlementOffset;
use App\Actions\Transportation\CloseDriverMonthlyStatement;
use App\Actions\Transportation\CompleteTransportationBooking;
use App\Actions\Transportation\RecordCollectionRefund;
use App\Actions\Transportation\RecordCustomerCollection;
use App\Actions\Transportation\RecordDriverCashHandover;
use App\Actions\Transportation\RecordDriverCommissionPayment;
use App\Actions\Transportation\ReverseDriverCashHandover;
use App\Actions\Transportation\ReverseDriverSettlementEntry;
use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\Transportation\RefundFundingSource;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Models\TransportationBooking;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use App\Models\TransportationSetting;
use App\Services\Transportation\DriverLedger;
use Database\Seeders\RolesPermissionsSeeder;

/**
 * Shared setup for the financial tests.
 *
 * The finance actions check authorization themselves, so every test needs a
 * real administrator holding real permissions — which means the permission
 * seeder has to have run. That, plus "configure a commission rate" and "call
 * an action as somebody", is all this trait provides; the assertions and the
 * scenarios stay in each test class where they are read.
 */
trait RecordsTransportationFinance
{
    private ?Admin $financeAdmin = null;

    private function seedPermissions(): void
    {
        $this->seed(RolesPermissionsSeeder::class);
    }

    /**
     * An administrator holding every financial permission — the normal
     * operator in these tests. Built once per test so the activity trail's
     * causer stays the same person throughout a scenario.
     *
     * @param  array<int, string>|null  $permissions
     */
    private function financeAdmin(?array $permissions = null): Admin
    {
        if ($permissions === null && $this->financeAdmin !== null) {
            return $this->financeAdmin;
        }

        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
        ]);

        $admin->givePermissionTo($permissions ?? [
            'transportation_bookings.view',
            'transportation_bookings.complete',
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
        ]);

        if ($permissions === null) {
            $this->financeAdmin = $admin;
        }

        return $admin;
    }

    /** An administrator holding only the permissions named. */
    private function adminWith(string ...$permissions): Admin
    {
        return $this->financeAdmin($permissions);
    }

    private function configureCommission(?string $percentage): TransportationSetting
    {
        $setting = TransportationSetting::current();
        $setting->forceFill(['driver_commission_percentage' => $percentage])->save();

        return $setting->refresh();
    }

    /** A confirmed booking with a driver on it, ready to be completed. */
    private function confirmedBooking(Driver $driver, string $price = '100.00'): TransportationBooking
    {
        return TransportationBooking::factory()
            ->confirmed((float) $price)
            ->assignedTo($driver)
            ->create();
    }

    private function complete(TransportationBooking $booking, ?Admin $admin = null): TransportationBooking
    {
        return app(CompleteTransportationBooking::class)->handle($booking, $admin ?? $this->financeAdmin());
    }

    /** @param  array<string, mixed>  $data */
    private function recordCollection(TransportationBooking $booking, array $data = [], ?Admin $admin = null): TransportationCustomerCollection
    {
        return app(RecordCustomerCollection::class)->handle($booking, $admin ?? $this->financeAdmin(), $data);
    }

    private function recordRefund(
        TransportationCustomerCollection $collection,
        string $amount,
        RefundFundingSource $fundedBy = RefundFundingSource::DriverCash,
        ?Admin $admin = null,
    ): TransportationCollectionRefund {
        return app(RecordCollectionRefund::class)->handle($collection, $admin ?? $this->financeAdmin(), [
            'amount_usd' => $amount,
            'funded_by' => $fundedBy,
            'notes' => 'Refund recorded by the test.',
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function recordHandover(
        Driver $driver,
        string $amount,
        array $extra = [],
        ?DriverMonthlyStatement $statement = null,
        ?Admin $admin = null,
    ): DriverCashHandover {
        return app(RecordDriverCashHandover::class)->handle(
            $driver,
            $admin ?? $this->financeAdmin(),
            array_merge(['amount_usd' => $amount], $extra),
            $statement,
        );
    }

    private function reverseHandover(DriverCashHandover $handover, ?Admin $admin = null): DriverCashHandover
    {
        return app(ReverseDriverCashHandover::class)->handle(
            $handover,
            $admin ?? $this->financeAdmin(),
            'Entered against the wrong driver.',
        );
    }

    /** @param  array<string, mixed>  $extra */
    private function applyOffset(
        Driver $driver,
        string $amount,
        array $extra = [],
        ?DriverMonthlyStatement $statement = null,
        ?Admin $admin = null,
    ): DriverSettlementEntry {
        return app(ApplyDriverSettlementOffset::class)->handle(
            $driver,
            $admin ?? $this->financeAdmin(),
            array_merge(['amount_usd' => $amount], $extra),
            $statement,
        );
    }

    /** @param  array<string, mixed>  $extra */
    private function payCommission(
        Driver $driver,
        string $amount,
        array $extra = [],
        ?DriverMonthlyStatement $statement = null,
        ?Admin $admin = null,
    ): DriverSettlementEntry {
        return app(RecordDriverCommissionPayment::class)->handle(
            $driver,
            $admin ?? $this->financeAdmin(),
            array_merge(['amount_usd' => $amount], $extra),
            $statement,
        );
    }

    private function reverseSettlementEntry(DriverSettlementEntry $entry, ?Admin $admin = null): DriverSettlementEntry
    {
        return app(ReverseDriverSettlementEntry::class)->handle(
            $entry,
            $admin ?? $this->financeAdmin(),
            'Posted in error.',
        );
    }

    private function closeStatement(DriverMonthlyStatement $statement, ?Admin $admin = null): DriverMonthlyStatement
    {
        return app(CloseDriverMonthlyStatement::class)->handle($statement, $admin ?? $this->financeAdmin());
    }

    private function ledger(): DriverLedger
    {
        return app(DriverLedger::class);
    }

    /** Asserts both balances at once, so a test reads as the account it is checking. */
    private function assertBalances(Driver $driver, string $companyReceivable, string $driverPayable): void
    {
        $balances = $this->ledger()->balances($driver->refresh());

        $this->assertSame($companyReceivable, $balances->companyReceivable, 'company receivable');
        $this->assertSame($driverPayable, $balances->driverPayable, 'driver payable');
    }
}
