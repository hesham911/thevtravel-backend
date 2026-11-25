<?php

namespace Tests\Feature\Transportation;

use App\Actions\Transportation\AssignDriverToBooking;
use App\Actions\Transportation\CancelTransportationBooking;
use App\Actions\Transportation\ConfirmTransportationBooking;
use App\Actions\Transportation\MoveTransportationBookingIntoReview;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Models\TransportationCustomerCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Transportation\Concerns\RecordsTransportationFinance;
use Tests\TestCase;

class TransportationFinancialStaleStateTest extends TestCase
{
    use RecordsTransportationFinance, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        $this->configureCommission('20.00');
    }

    public function test_stale_completion_cannot_rewrite_historical_commission_after_the_rate_changes(): void
    {
        $booking = $this->confirmedBooking(Driver::factory()->create(), '200.00');
        $stale = $booking->fresh();
        $this->complete($booking);
        $this->configureCommission('50.00');

        $this->expectException(TransportationBookingException::class);
        try {
            $this->complete($stale);
        } finally {
            $this->assertSame('40.00', $booking->fresh()->driver_commission_amount_usd);
            $this->assertSame('20.00', $booking->fresh()->driver_commission_percentage);
        }
    }

    public function test_stale_cancellation_cannot_remove_completed_driver_earnings(): void
    {
        $booking = $this->confirmedBooking(Driver::factory()->create(), '200.00');
        $stale = $booking->fresh();
        $this->complete($booking);

        $this->expectException(TransportationBookingException::class);
        try {
            app(CancelTransportationBooking::class)->handle($stale, $this->financeAdmin(), 'Cancelled from stale page');
        } finally {
            $this->assertSame('40.00', $this->ledger()->earnedCommissionsTotal($booking->driver));
        }
    }

    public function test_stale_confirmation_cannot_replace_the_completed_fare(): void
    {
        $booking = TransportationBooking::factory()->assignedTo(Driver::factory()->create())->create();
        $stale = $booking->fresh();
        app(ConfirmTransportationBooking::class)->handle($booking, $this->financeAdmin(), ['price_usd' => '200.00', 'pickup_at' => $booking->pickup_at]);
        $this->complete($booking);

        $this->expectException(TransportationBookingException::class);
        try {
            app(ConfirmTransportationBooking::class)->handle($stale, $this->financeAdmin(), ['price_usd' => '999.00', 'pickup_at' => $stale->pickup_at]);
        } finally {
            $this->assertSame('200.00', $booking->fresh()->confirmed_price_usd);
            $this->assertSame('200.00', $this->ledger()->completedRevenueTotal($booking->driver));
        }
    }

    public function test_stale_review_cannot_hide_a_completed_trip_from_the_ledger(): void
    {
        $booking = TransportationBooking::factory()->assignedTo(Driver::factory()->create())->create();
        $stale = $booking->fresh();
        app(ConfirmTransportationBooking::class)->handle($booking, $this->financeAdmin(), ['price_usd' => '200.00', 'pickup_at' => $booking->pickup_at]);
        $this->complete($booking);

        $this->expectException(TransportationBookingException::class);
        try {
            app(MoveTransportationBookingIntoReview::class)->handle($stale, $this->financeAdmin());
        } finally {
            $this->assertSame('40.00', $this->ledger()->earnedCommissionsTotal($booking->driver));
        }
    }

    public function test_stale_assignment_cannot_reassign_a_completed_trip(): void
    {
        $driver = Driver::factory()->create();
        $booking = $this->confirmedBooking($driver);
        $stale = $booking->fresh();
        $this->complete($booking);
        $replacement = Driver::factory()->create();

        $this->expectException(TransportationBookingException::class);
        try {
            app(AssignDriverToBooking::class)->handle($stale, $replacement, $this->financeAdmin());
        } finally {
            $this->assertSame($driver->getKey(), $booking->fresh()->driver_id);
            $this->assertSame(0, $booking->assignments()->count());
        }
    }

    public function test_stale_collection_cannot_record_cash_after_cancellation(): void
    {
        $booking = $this->confirmedBooking(Driver::factory()->create());
        $stale = $booking->fresh();
        app(CancelTransportationBooking::class)->handle($booking, $this->financeAdmin(), 'Customer cancelled');

        $this->expectException(TransportationFinanceException::class);
        try {
            $this->recordCollection($stale);
        } finally {
            $this->assertSame(0, TransportationCustomerCollection::query()->count());
        }
    }

    public function test_collection_uses_the_current_driver_when_the_caller_loaded_an_older_assignment(): void
    {
        $original = Driver::factory()->create();
        $replacement = Driver::factory()->create();
        $booking = $this->confirmedBooking($original, '200.00');
        $stale = $booking->fresh();
        app(AssignDriverToBooking::class)->handle($booking, $replacement, $this->financeAdmin());

        $collection = $this->recordCollection($stale);

        $this->assertSame($replacement->getKey(), $collection->driver_id);
        $this->assertSame('0.00', $this->ledger()->collectionsTotal($original));
        $this->assertSame('200.00', $this->ledger()->collectionsTotal($replacement));
    }

    public function test_reassignment_history_uses_the_current_previous_driver(): void
    {
        $original = Driver::factory()->create();
        $replacement = Driver::factory()->create();
        $final = Driver::factory()->create();
        $booking = $this->confirmedBooking($original);
        $stale = $booking->fresh();
        app(AssignDriverToBooking::class)->handle($booking, $replacement, $this->financeAdmin());

        app(AssignDriverToBooking::class)->handle($stale, $final, $this->financeAdmin());

        $this->assertSame($replacement->getKey(), $booking->assignments()->latest('id')->first()->previous_driver_id);
        $this->assertSame($final->getKey(), $booking->fresh()->driver_id);
    }
}
