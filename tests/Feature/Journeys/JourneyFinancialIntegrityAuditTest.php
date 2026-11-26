<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CompleteJourneyBooking;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\OverrideJourneyBookingPrice;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\RemoveBookingFromDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Transportation\DriverLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class JourneyFinancialIntegrityAuditTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Http::preventStrayRequests();
        Notification::fake();
        $this->seedPermissions();
    }

    public function test_public_private_lifecycle_reconciles_without_inventing_partial_collections(): void
    {
        $booking = $this->publicBooking($this->publishedJourney(), 'private', 1);
        $this->crewAndConfirm($booking);
        $this->assertSame('324.00', $booking->final_price_amount);
        $this->assertSame('324.00', $booking->outstandingCustomerAmount());
        $this->assertSame('240.00', $booking->operating_cost_usd);

        try {
            app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin(), ['amount' => '100.00']);
            $this->fail('Partial collection must be refused by the current contract.');
        } catch (JourneyFinanceException) {
            $this->assertFalse($booking->isCustomerCollected());
        }

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());
        app(RecordTourGuidePayment::class)->handle($booking, $this->journeyAdmin());
        app(CompleteJourneyBooking::class)->handle($booking, $this->journeyAdmin());
        $balances = app(DriverLedger::class)->balances($booking->driver);

        $this->assertSame('324.00', $collection->amount);
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
        $this->assertSame('40.00', $booking->tour_guide_paid_amount);
        $this->assertSame('20.00', $booking->driver_compensation_earned_amount);
        $this->assertSame('324.00', $balances->companyReceivable);
        $this->assertSame('20.00', $balances->driverPayable);
        $this->assertSame('84.00', $booking->original_price_breakdown['profit']);
        $this->assertSame('264.00', $booking->expectedGrossMargin());
        $this->assertDatabaseHas('activity_log', ['description' => 'journey_collection.recorded', 'subject_id' => $collection->id]);
        Notification::assertNothingSent();
    }

    public function test_public_groups_share_fixed_costs_and_reconcile_recorded_actual_expenses(): void
    {
        $journey = $this->publishedJourney();
        $first = $this->publicBooking($journey, 'group', 4);
        $second = $this->publicBooking($journey, 'group', 4);
        $snapshots = [$first->original_price_breakdown, $second->original_price_breakdown];
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $first->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $first);
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $second);
        app(UpdateJourneyDeparture::class)->recordActualCosts($this->journeyAdmin(), $departure, '10000.00', '2000.00', '16000.00', '8000.00', 'Audit fixtures', '1000.00', egpPerUsd: '50.0000');

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertSame(8, $economics->passengerCount);
        $this->assertSame('1200.00', $economics->revenueUsd);
        $this->assertSame('36000.00', $economics->estimatedCostEgp);
        $this->assertSame('720.00', $economics->estimatedCostUsd);
        $this->assertSame('480.00', $economics->estimatedProfitUsd());
        $this->assertSame('37000.00', $economics->actualCostEgp);
        $this->assertSame('740.00', $economics->actualCostUsd);
        $this->assertSame('460.00', $economics->actualProfitUsd());
        $this->assertSame($snapshots, [$first->fresh()->original_price_breakdown, $second->fresh()->original_price_breakdown]);
        $this->assertSame('480.00', $first->operating_cost_usd);
        $this->assertSame('480.00', $second->operating_cost_usd);
        $this->assertSame('600.00', $first->outstandingCustomerAmount());
        $this->assertSame('600.00', $second->outstandingCustomerAmount());
    }

    #[DataProvider('approvedParties')]
    public function test_public_discounted_prices_keep_full_operating_costs_through_collection(string $type, int $adults, int $children, int $young, string $total, string $cost, string $profit): void
    {
        $booking = $this->publicBooking($this->journeyWithMinibus(), $type, $adults, $children, $young);
        $this->crewAndConfirm($booking);
        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());

        $this->assertSame($total, $booking->original_price_amount);
        $this->assertSame($total, $collection->amount);
        $this->assertSame($cost, $booking->operating_cost_usd);
        $this->assertSame($profit, $booking->original_price_breakdown['profit']);
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
        $this->assertSame($adults + $children + $young, $booking->traveler_count);
    }

    public static function approvedParties(): array
    {
        return [
            'private adult' => ['private', 1, 0, 0, '324.00', '240.00', '84.00'],
            'private child' => ['private', 1, 1, 0, '304.50', '300.00', '4.50'],
            'private free child' => ['private', 1, 0, 1, '203.00', '300.00', '-97.00'],
            'private mixed' => ['private', 1, 1, 1, '243.00', '360.00', '-117.00'],
            'group adults' => ['group', 4, 0, 0, '600.00', '480.00', '120.00'],
            'group half price' => ['group', 3, 1, 0, '525.00', '480.00', '45.00'],
            'group free child loss' => ['group', 3, 0, 1, '450.00', '480.00', '-30.00'],
            'group mixed loss' => ['group', 2, 1, 1, '375.00', '480.00', '-105.00'],
            // $1 325 over twelve is $110.4166…: the unit rounds to
            // $111 at the automatic-pricing limit, giving $1 332 revenue.
            'largest automatically priced group' => ['group', 12, 0, 0, '1332.00', '1060.00', '272.00'],
        ];
    }

    public static function manualInquiryPartySizes(): array
    {
        return [
            'first manual party' => [13],
            'formerly automatic sixteen' => [16],
            'above former limit' => [17],
        ];
    }

    #[DataProvider('manualInquiryPartySizes')]
    public function test_public_parties_above_twelve_are_unpriced_inquiries_without_signed_quotes(int $travelers): void
    {
        $journey = $this->journeyWithMinibus();
        $party = [
            'booking_type' => 'group', 'travel_date' => now()->addDays(14)->toDateString(),
            'adults_count' => $travelers,
        ];

        $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $party)
            ->assertOk()
            ->assertJsonPath('data.price_on_request', true)
            ->assertJsonPath('data.total', null)
            ->assertJsonPath('data.quote_token', null);
        $this->assertDatabaseCount('journey_bookings', 0);

        $reference = $this->postJson('/api/public/journey-bookings', [
            ...$party, 'journey_id' => $journey->id, 'full_name' => 'Manual Inquiry Guest',
            'phone_country_code' => '+20', 'phone_number' => '1012345678',
        ])->assertCreated()
            ->assertJsonPath('data.price.price_on_request', true)
            ->assertJsonPath('data.price.calculated_total', null)
            ->json('data.reference');

        $booking = JourneyBooking::query()->where('reference', $reference)->sole();
        $this->assertSame($travelers, $booking->traveler_count);
        $this->assertSame(JourneyBookingStatus::Pending, $booking->status);
        $this->assertNull($booking->original_price_amount);
        $this->assertNull($booking->final_price_amount);
        $this->assertNull($booking->operating_cost_egp);
        $this->assertNull($booking->operating_cost_usd);
        $this->assertNull($booking->markup_percentage_used);
        $this->assertSame('manual_group_pricing', $booking->original_price_breakdown['pricing_pending_reason']);
        $this->assertDatabaseCount('journey_customer_collections', 0);
    }

    public function test_sixteen_person_inquiry_requires_manual_price_and_preserves_its_snapshot_through_collection(): void
    {
        $booking = $this->publicBooking($this->journeyWithMinibus(), 'group', 16);
        $snapshot = $booking->original_price_breakdown;
        $before = $booking->fresh()->getRawOriginal();

        try {
            app(ConfirmJourneyBooking::class)->handle($booking, $this->journeyAdmin());
            $this->fail('An unpriced inquiry must not be confirmed before a price is agreed.');
        } catch (JourneyBookingException $exception) {
            $this->assertSame(__('admin.journey_bookings.error_confirmation_needs_price'), $exception->getMessage());
            $this->assertSame($before, $booking->fresh()->getRawOriginal());
            $this->assertDatabaseCount('journey_customer_collections', 0);
        }

        app(OverrideJourneyBookingPrice::class)->handle($booking, $this->journeyAdmin(), '1600.00', 'Manually agreed group price');
        $this->crewAndConfirm($booking);
        $this->assertSame('1600.00', $booking->final_price_amount);
        $this->assertSame('1600.00', $booking->outstandingCustomerAmount());

        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());

        $this->assertSame('1600.00', $collection->amount);
        $this->assertSame('1600.00', app(DriverLedger::class)->balances($booking->driver)->companyReceivable);
        $this->assertSame('0.00', $booking->refresh()->outstandingCustomerAmount());
        $this->assertSame(16, $booking->traveler_count);
        $this->assertNull($booking->original_price_amount);
        $this->assertNull($booking->operating_cost_usd);
        $this->assertSame($snapshot, $booking->fresh()->original_price_breakdown);
    }

    public function test_cancelling_a_paid_public_journey_preserves_cash_and_guide_payment_evidence(): void
    {
        $booking = $this->publicBooking($this->publishedJourney(), 'private', 1);
        $this->crewAndConfirm($booking);
        $collection = app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());
        app(RecordTourGuidePayment::class)->handle($booking, $this->journeyAdmin());

        app(CancelJourneyBooking::class)->handle($booking, $this->journeyAdmin(), 'Audit cancellation');

        $this->assertSame(JourneyBookingStatus::Cancelled, $booking->status);
        $this->assertSame('324.00', $collection->fresh()->amount);
        $this->assertSame('40.00', $booking->tour_guide_paid_amount);
        $this->assertSame('324.00', app(DriverLedger::class)->balances($booking->driver)->companyReceivable);
        $this->assertSame('0.00', app(DriverLedger::class)->balances($booking->driver)->driverPayable);
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
    }

    public function test_processed_booking_snapshot_and_driver_balances_ignore_current_pricing_changes(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'private', 1, 1, 1);
        $this->crewAndConfirm($booking);
        app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());
        app(CompleteJourneyBooking::class)->handle($booking, $this->journeyAdmin());
        $snapshot = $booking->original_price_breakdown;
        $this->configureExchangeRate('60.0000');
        $journey->forceFill(['private_vehicle_cost_egp' => '20000.00', 'guide_cost_egp' => '5000.00', 'private_markup_percentage' => '75.00'])->save();

        $booking->refresh();
        $balances = app(DriverLedger::class)->balances($booking->driver);

        $this->assertSame($snapshot, $booking->original_price_breakdown);
        $this->assertSame('243.00', $booking->payablePrice());
        $this->assertSame('360.00', $booking->operating_cost_usd);
        $this->assertSame('50.0000', $booking->egp_per_usd_used);
        $this->assertSame('35.00', $booking->markup_percentage_used);
        $this->assertSame('243.00', $balances->companyReceivable);
        $this->assertSame('20.00', $balances->driverPayable);
        $this->assertSame('0.00', $booking->outstandingCustomerAmount());
    }

    public function test_stale_collection_is_rejected_after_cancellation(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();
        app(CancelJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin(), 'Cancelled on another page');

        try {
            app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());
            $this->fail('Cancelled booking must not accept a stale collection.');
        } catch (JourneyFinanceException) {
            $this->assertDatabaseCount('journey_customer_collections', 0);
        }
    }

    public function test_completion_uses_current_driver_agreement_instead_of_stale_compensation(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();
        $driver = Driver::factory()->create();
        app(AssignJourneyDriver::class)->handle($booking->fresh(), $this->journeyAdmin(), $driver, ['compensation_type' => 'fixed', 'amount' => '80.00']);

        $completed = app(CompleteJourneyBooking::class)->handle($booking, $this->journeyAdmin());

        $this->assertSame($driver->id, $completed->completed_driver_id);
        $this->assertSame('80.00', $completed->driver_compensation_earned_amount);
    }

    public function test_stale_price_override_cannot_rewrite_confirmed_price(): void
    {
        $booking = JourneyBooking::factory()->readyToConfirm()->create();
        app(ConfirmJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin());
        $price = $booking->fresh()->final_price_amount;

        try {
            app(OverrideJourneyBookingPrice::class)->handle($booking, $this->journeyAdmin(), '1.00', 'Stale page');
            $this->fail('Confirmed price must remain locked.');
        } catch (JourneyBookingException) {
            $this->assertSame($price, $booking->fresh()->final_price_amount);
        }
    }

    public function test_stale_confirmation_cannot_resurrect_cancelled_booking(): void
    {
        $booking = JourneyBooking::factory()->readyToConfirm()->create();
        app(CancelJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin(), 'Cancelled elsewhere');

        try {
            app(ConfirmJourneyBooking::class)->handle($booking, $this->journeyAdmin());
            $this->fail('Cancelled booking must stay cancelled.');
        } catch (JourneyBookingException) {
            $this->assertSame(JourneyBookingStatus::Cancelled, $booking->fresh()->status);
        }
    }

    public function test_stale_driver_assignment_cannot_change_a_completed_booking(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();
        app(CompleteJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin());
        $driverId = $booking->driver_id;

        try {
            app(AssignJourneyDriver::class)->handle($booking, $this->journeyAdmin(), Driver::factory()->create(), ['compensation_type' => 'fixed', 'amount' => '80.00']);
            $this->fail('Completed agreement must remain locked.');
        } catch (JourneyBookingException) {
            $this->assertSame($driverId, $booking->fresh()->driver_id);
        }
    }

    public function test_stale_guide_assignment_cannot_replace_a_paid_guide(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();
        app(RecordTourGuidePayment::class)->handle($booking->fresh(), $this->journeyAdmin());
        $guideId = $booking->tour_guide_id;

        try {
            app(AssignTourGuide::class)->handle($booking, $this->journeyAdmin(), TourGuide::factory()->create(), ['fee_amount' => '90.00']);
            $this->fail('Paid guide agreement must remain locked.');
        } catch (JourneyFinanceException) {
            $this->assertSame($guideId, $booking->fresh()->tour_guide_id);
        }
    }

    public function test_stale_guide_payment_is_rejected_after_cancellation(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();
        app(CancelJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin(), 'Cancelled elsewhere');

        try {
            app(RecordTourGuidePayment::class)->handle($booking, $this->journeyAdmin());
            $this->fail('Cancelled booking must not accept a guide payment.');
        } catch (JourneyFinanceException) {
            $this->assertNull($booking->fresh()->tour_guide_paid_at);
        }
    }

    public function test_failed_collection_audit_log_rolls_back_the_financial_entry(): void
    {
        $booking = JourneyBooking::factory()->confirmed()->create();
        $activityClass = config('activitylog.activity_model');
        $activityClass::creating(static function (): void {
            throw new RuntimeException('Simulated audit storage failure');
        });

        try {
            app(RecordJourneyCustomerCollection::class)->handle($booking, $this->journeyAdmin());
            $this->fail('Audit storage failure must escape.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated audit storage failure', $exception->getMessage());
            $this->assertDatabaseCount('journey_customer_collections', 0);
        } finally {
            $activityClass::flushEventListeners();
        }
    }

    public function test_departure_removal_rechecks_closed_status_and_preserves_assignment(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'group', 4);
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $booking->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
        $booking->refresh();
        app(UpdateJourneyDeparture::class)->setStatus($this->journeyAdmin(), $departure->fresh(), JourneyDepartureStatus::Completed);

        try {
            app(RemoveBookingFromDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
            $this->fail('A closed departure must retain its assignments.');
        } catch (JourneyDepartureException) {
            $this->assertSame($departure->id, $booking->fresh()->journey_departure_id);
        }
    }

    public function test_departure_removal_records_the_explicit_authorized_admin_without_a_session(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'group', 4);
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $booking->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);

        app(RemoveBookingFromDeparture::class)->handle($this->journeyAdmin(), $departure, $booking->fresh());

        $this->assertNull($booking->fresh()->journey_departure_id);
        $this->assertSame($this->journeyAdmin()->id, $departure->fresh()->updated_by_admin_id);
    }

    public function test_recorded_actual_usd_profit_survives_exchange_rate_change(): void
    {
        $journey = $this->publishedJourney();
        $booking = $this->publicBooking($journey, 'group', 4);
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $booking->travel_date->toDateString());
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
        app(UpdateJourneyDeparture::class)->recordActualCosts($this->journeyAdmin(), $departure, '10000.00', '2000.00', '8000.00', '4000.00', egpPerUsd: '50.0000');
        $before = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->configureExchangeRate('60.0000');

        $after = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertSame('480.00', $before->actualCostUsd);
        $this->assertSame('120.00', $before->actualProfitUsd());
        $this->assertSame('480.00', $after->actualCostUsd);
        $this->assertSame('120.00', $after->actualProfitUsd());
        $this->assertSame('24000.00', $after->actualCostEgp);
        $this->assertSame('480.00', $booking->fresh()->operating_cost_usd);
    }

    #[DataProvider('invalidQuoteTokens')]
    public function test_public_booking_rejects_expired_tampered_or_future_quotes(string $failure): void
    {
        $journey = $this->publishedJourney();
        $party = ['booking_type' => 'private', 'travel_date' => now()->addDays(14)->toDateString(), 'adults_count' => 1];
        $token = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $party)->assertOk()->json('data.quote_token');

        if ($failure === 'expired') {
            $this->travel((int) config('journeys.quote_ttl_minutes') + 1)->minutes();
        } elseif ($failure === 'future') {
            $this->travel(-2)->minutes();
        } else {
            $token = 'tampered-'.$token;
        }

        $this->postJson('/api/public/journey-bookings', [
            ...$party, 'journey_id' => $journey->id, 'full_name' => 'Invalid Quote Guest',
            'phone_country_code' => '+20', 'phone_number' => '1012345678', 'quote_token' => $token,
        ])->assertConflict();

        $this->assertDatabaseCount('journey_bookings', 0);
    }

    public static function invalidQuoteTokens(): array
    {
        return ['expired' => ['expired'], 'tampered' => ['tampered'], 'future' => ['future']];
    }

    private function publicBooking(Journey $journey, string $type, int $adults, int $children = 0, int $young = 0): JourneyBooking
    {
        $party = ['booking_type' => $type, 'travel_date' => now()->addDays(14)->toDateString(), 'adults_count' => $adults, 'children_count' => $children, 'young_children_count' => $young];
        $token = $this->postJson("/api/public/journeys/{$journey->slug}/price-quote", $party)->assertOk()->json('data.quote_token');
        $reference = $this->postJson('/api/public/journey-bookings', [
            ...$party, 'journey_id' => $journey->id, 'full_name' => 'Financial Audit Guest',
            'phone_country_code' => '+20', 'phone_number' => '1012345678', 'quote_token' => $token,
        ])->assertCreated()->json('data.reference');

        return JourneyBooking::query()->where('reference', $reference)->sole();
    }

    private function crewAndConfirm(JourneyBooking $booking): void
    {
        app(AssignJourneyDriver::class)->handle($booking, $this->journeyAdmin(), Driver::factory()->create(), ['compensation_type' => 'fixed', 'amount' => '20.00']);
        app(AssignTourGuide::class)->handle($booking, $this->journeyAdmin(), TourGuide::factory()->create(), ['fee_amount' => '40.00']);
        app(ConfirmJourneyBooking::class)->handle($booking, $this->journeyAdmin());
    }
}
