<?php

namespace Tests\Feature\Transportation;

use App\Actions\Transportation\AssignDriverToBooking;
use App\Actions\Transportation\CancelTransportationBooking;
use App\Enums\Transportation\RefundFundingSource;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationCustomerCollection;
use App\Support\Transportation\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

/**
 * Recording that a driver took the fare from the customer, and the refunds
 * that correct one.
 *
 * Two things are checked repeatedly because they are the ones most easily
 * lost: a collection is never inferred from the booking's lifecycle, and the
 * driver it is attributed to never changes afterwards.
 */
class CustomerCollectionTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedPermissions();
        $this->configureCommission('20.00');
    }

    // ── Recording a collection ─────────────────────────────────────────────

    public function test_a_collection_is_recorded_against_a_confirmed_assigned_booking(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '120.00');
        $admin = $this->financeAdmin();

        $collection = $this->recordCollection($booking, ['notes' => 'Paid at the airport.']);

        $this->assertSame($booking->getKey(), $collection->transportation_booking_id);
        $this->assertSame($driver->getKey(), $collection->driver_id);
        $this->assertSame('120.00', Money::parse($collection->amount_usd));
        $this->assertSame('USD', $collection->currency);
        $this->assertSame($admin->getKey(), $collection->recorded_by_admin_id);
        $this->assertNotNull($collection->collected_at);
        $this->assertDatabaseHas('activity_log', [
            'description' => 'transportation_collection.recorded',
            'causer_id' => $admin->getKey(),
        ]);
    }

    public function test_the_amount_defaults_to_the_agreed_fare(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '87.50');

        $collection = $this->recordCollection($booking);

        $this->assertSame('87.50', Money::parse($collection->amount_usd));
    }

    public function test_an_amount_that_is_not_the_agreed_fare_is_refused(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');

        try {
            $this->recordCollection($booking, ['amount_usd' => '90.00']);
            $this->fail('A part payment should have been refused.');
        } catch (TransportationFinanceException $exception) {
            $this->assertStringContainsString('$100.00', $exception->getMessage());
            $this->assertStringContainsString('$90.00', $exception->getMessage());
        }

        $this->assertSame(0, TransportationCustomerCollection::query()->count());
    }

    public function test_a_second_collection_on_the_same_booking_is_refused(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $this->recordCollection($booking);

        try {
            $this->recordCollection($booking->refresh());
            $this->fail('A duplicate collection should have been refused.');
        } catch (TransportationFinanceException $exception) {
            $this->assertSame(
                __('admin.transportation_finance.error_collection_already_recorded'),
                $exception->getMessage(),
            );
        }

        $this->assertSame(1, TransportationCustomerCollection::query()->count());
    }

    public function test_the_unique_index_is_the_authority_on_duplicates(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        TransportationCustomerCollection::factory()->forBooking($booking)->create();

        // Inserting a second row directly — what a concurrent request would
        // do between another's check and its write — is refused by the
        // database itself.
        $this->expectException(UniqueConstraintViolationException::class);

        TransportationCustomerCollection::factory()->forBooking($booking)->create();
    }

    public function test_a_collection_needs_an_agreed_price(): void
    {
        $driver = Driver::factory()->create();
        $booking = TransportationBooking::factory()->assignedTo($driver)->create();

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_collection_needs_price'));

        $this->recordCollection($booking);
    }

    public function test_a_collection_needs_a_driver(): void
    {
        $booking = TransportationBooking::factory()->confirmed(100.00)->create();

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_collection_needs_driver'));

        $this->recordCollection($booking);
    }

    public function test_a_collection_cannot_be_recorded_on_a_cancelled_booking(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        app(CancelTransportationBooking::class)->handle($booking, $this->financeAdmin(), 'Flight cancelled.');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_collection_cancelled'));

        $this->recordCollection($booking->refresh());
    }

    public function test_recording_a_collection_requires_its_own_permission(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $viewer = $this->adminWith('transportation_collections.view');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_unauthorized'));

        $this->recordCollection($booking, [], $viewer);
    }

    public function test_the_dispatch_permissions_do_not_grant_collection_recording(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $dispatcher = $this->adminWith(
            'transportation_bookings.view',
            'transportation_bookings.confirm',
            'transportation_bookings.assign_driver',
            'transportation_bookings.complete',
        );

        $this->assertFalse($dispatcher->can('create', TransportationCustomerCollection::class));

        $this->expectException(TransportationFinanceException::class);

        $this->recordCollection($booking, [], $dispatcher);
    }

    // ── Separation from the lifecycle ──────────────────────────────────────

    public function test_confirming_and_completing_a_booking_record_no_collection(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');

        $this->assertFalse($booking->hasRecordedCollection());

        $this->complete($booking);
        $booking->refresh();

        $this->assertSame(TransportationBookingStatus::Completed, $booking->status);
        $this->assertFalse($booking->hasRecordedCollection());
        $this->assertSame(0, TransportationCustomerCollection::query()->count());
    }

    public function test_a_completed_booking_without_a_collection_is_flagged(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $this->complete($booking);

        $this->assertTrue($booking->refresh()->isAwaitingCollectionRecord());
        $this->assertCount(1, $this->ledger()->completedBookingsAwaitingCollection($driver));

        $this->recordCollection($booking->refresh());

        $this->assertFalse($booking->refresh()->isAwaitingCollectionRecord());
        $this->assertCount(0, $this->ledger()->completedBookingsAwaitingCollection($driver->refresh()));
    }

    public function test_a_fare_can_be_collected_before_the_trip_is_completed(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '150.00');

        $this->recordCollection($booking);
        $this->assertSame('150.00', $this->ledger()->collectionsTotal($driver));

        // Completing afterwards leaves the collection exactly as recorded and
        // adds only the commission.
        $this->complete($booking->refresh());

        $this->assertSame('150.00', $this->ledger()->collectionsTotal($driver));
        $this->assertBalances($driver, companyReceivable: '150.00', driverPayable: '30.00');
    }

    // ── Collecting-driver integrity ────────────────────────────────────────

    public function test_reassigning_the_booking_does_not_move_the_recorded_cash(): void
    {
        $original = Driver::factory()->create();
        $replacement = Driver::factory()->create();
        $booking = $this->confirmedBooking($original, '200.00');
        $this->recordCollection($booking);

        app(AssignDriverToBooking::class)->handle($booking->refresh(), $replacement, $this->financeAdmin());

        // The money stays with the driver who took it.
        $this->assertSame($original->getKey(), $booking->refresh()->customerCollection->driver_id);
        $this->assertSame('200.00', $this->ledger()->collectionsTotal($original));
        $this->assertSame('0.00', $this->ledger()->collectionsTotal($replacement));
    }

    public function test_completion_is_refused_when_another_driver_collected_the_fare(): void
    {
        $collecting = Driver::factory()->create();
        $replacement = Driver::factory()->create();
        $booking = $this->confirmedBooking($collecting, '200.00');
        $this->recordCollection($booking);
        app(AssignDriverToBooking::class)->handle($booking->refresh(), $replacement, $this->financeAdmin());

        try {
            $this->complete($booking->refresh());
            $this->fail('Completion should have been refused on a collecting-driver mismatch.');
        } catch (TransportationFinanceException $exception) {
            $this->assertStringContainsString($collecting->name, $exception->getMessage());
            $this->assertStringContainsString($replacement->name, $exception->getMessage());
        }

        // Nothing moved: no earning was created for either driver.
        $this->assertSame(TransportationBookingStatus::Confirmed, $booking->refresh()->status);
        $this->assertSame('0.00', $this->ledger()->earnedCommissionsTotal($collecting));
        $this->assertSame('0.00', $this->ledger()->earnedCommissionsTotal($replacement));
    }

    public function test_the_discrepancy_is_resolved_by_putting_the_collecting_driver_back(): void
    {
        $collecting = Driver::factory()->create();
        $replacement = Driver::factory()->create();
        $booking = $this->confirmedBooking($collecting, '200.00');
        $this->recordCollection($booking);
        app(AssignDriverToBooking::class)->handle($booking->refresh(), $replacement, $this->financeAdmin());
        app(AssignDriverToBooking::class)->handle($booking->refresh(), $collecting, $this->financeAdmin());

        $this->complete($booking->refresh());

        $this->assertBalances($collecting, companyReceivable: '200.00', driverPayable: '40.00');
        $this->assertBalances($replacement, companyReceivable: '0.00', driverPayable: '0.00');
    }

    public function test_a_collection_after_completion_is_attributed_to_the_completing_driver(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '90.00');
        $this->complete($booking);

        $collection = $this->recordCollection($booking->refresh());

        $this->assertSame($driver->getKey(), $collection->driver_id);
        $this->assertSame($booking->refresh()->completed_driver_id, $collection->driver_id);
    }

    // ── Cancellation after collection, and refunds ─────────────────────────

    public function test_cancelling_after_a_collection_keeps_the_record_and_the_liability(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '160.00');
        $collection = $this->recordCollection($booking);

        app(CancelTransportationBooking::class)->handle($booking->refresh(), $this->financeAdmin(), 'Customer no-show.');

        // The collection is untouched, no commission arises, and the cash is
        // still accounted for as owed to the company.
        $this->assertDatabaseHas('transportation_customer_collections', ['id' => $collection->getKey()]);
        $this->assertBalances($driver, companyReceivable: '160.00', driverPayable: '0.00');
        $this->assertNull($booking->refresh()->driver_commission_amount_usd);
    }

    public function test_a_driver_funded_refund_reduces_what_the_driver_owes(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '160.00');
        $collection = $this->recordCollection($booking);
        app(CancelTransportationBooking::class)->handle($booking->refresh(), $this->financeAdmin(), 'Customer no-show.');

        $this->recordRefund($collection, '160.00', RefundFundingSource::DriverCash);

        $this->assertBalances($driver, companyReceivable: '0.00', driverPayable: '0.00');
        // The original collection is still there — the liability was
        // discharged, not erased.
        $this->assertDatabaseHas('transportation_customer_collections', ['id' => $collection->getKey()]);
        $this->assertSame('160.00', $this->ledger()->collectionsTotal($driver));
    }

    public function test_a_company_funded_refund_does_not_reduce_what_the_driver_owes(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '160.00');
        $collection = $this->recordCollection($booking);

        $this->recordRefund($collection, '160.00', RefundFundingSource::Company);

        // The company paid the customer back; the driver is still holding the
        // cash they collected and still owes it. Reducing the receivable here
        // as well would discharge one obligation twice.
        $this->assertBalances($driver, companyReceivable: '160.00', driverPayable: '0.00');
        $this->assertSame('160.00', $this->ledger()->companyFundedRefundsTotal($driver));
        $this->assertSame('0.00', $this->ledger()->driverFundedRefundsTotal($driver));
    }

    public function test_a_partial_refund_leaves_the_remainder_owed(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '200.00');
        $collection = $this->recordCollection($booking);

        $this->recordRefund($collection, '50.00');

        $this->assertBalances($driver, companyReceivable: '150.00', driverPayable: '0.00');
        $this->assertSame('150.00', $collection->refresh()->outstanding_amount_usd);
    }

    public function test_refunds_cannot_exceed_the_collected_fare(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $collection = $this->recordCollection($booking);
        $this->recordRefund($collection, '60.00');

        try {
            $this->recordRefund($collection->refresh(), '60.00');
            $this->fail('An over-refund should have been refused.');
        } catch (TransportationFinanceException $exception) {
            $this->assertStringContainsString('$40.00', $exception->getMessage());
        }

        $this->assertSame('40.00', $collection->refresh()->outstanding_amount_usd);
    }

    public function test_recording_a_refund_requires_the_refund_permission(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $collection = $this->recordCollection($booking);
        $recorder = $this->adminWith('transportation_collections.view', 'transportation_collections.create');

        $this->expectException(TransportationFinanceException::class);
        $this->expectExceptionMessage(__('admin.transportation_finance.error_unauthorized'));

        $this->recordRefund($collection, '10.00', RefundFundingSource::DriverCash, $recorder);
    }

    public function test_a_collection_is_immutable_and_undeletable_by_policy(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver, '100.00');
        $collection = $this->recordCollection($booking);
        $superAdmin = Admin::factory()->create();
        $superAdmin->assignRole('super_admin');

        // Not even a super admin may edit or delete a posted collection: a
        // correction is a refund entry, which keeps the original on the books.
        $this->assertFalse($superAdmin->can('update', $collection));
        $this->assertFalse($superAdmin->can('delete', $collection));
    }
}
