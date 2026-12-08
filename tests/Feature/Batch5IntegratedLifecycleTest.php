<?php

namespace Tests\Feature;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\RecordDepartureExpense;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\RecordTransportationFeePayment;
use App\Actions\Transportation\RecordDriverCashHandover;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Journeys\JourneyDepartureReadiness;
use App\Services\Journeys\JourneyOperationalQueries;
use App\Services\Transportation\DriverLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

class Batch5IntegratedLifecycleTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    public function test_public_group_bookings_complete_and_reconcile_independently_calculated_financial_walkthrough(): void
    {
        Http::preventStrayRequests();
        Notification::fake();
        $this->seedPermissions();
        $admin = $this->journeyAdmin();
        $this->actingAs($admin, 'admin');
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00', 'UTC'));
        $journey = $this->publishedJourney();
        $date = '2026-12-09';
        $bookings = [];
        for ($party = 1; $party <= 2; $party++) {
            $data = ['booking_type' => 'group', 'travel_date' => $date, 'adults_count' => 4, 'children_count' => 0, 'young_children_count' => 0];
            $quote = $this->postJson('/api/public/journeys/'.$journey->slug.'/price-quote', $data)->assertOk();
            $quote->assertJsonPath('data.total', '600.00')->assertJsonPath('data.currency', 'USD');
            $response = $this->postJson('/api/public/journey-bookings', [
                ...$data, 'journey_id' => $journey->id, 'full_name' => 'TEST ONLY Batch 5 group '.$party,
                'phone_country_code' => '+20', 'phone_number' => '1012345678', 'quote_token' => $quote->json('data.quote_token'),
            ])->assertCreated();
            $booking = JourneyBooking::query()->where('reference', $response->json('data.reference'))->sole();
            $this->assertSame('600.00', $booking->original_price_amount);
            app(ConfirmJourneyBooking::class)->handle($booking, $admin);
            $bookings[] = $booking->fresh();
        }
        $originalQuotes = array_map(fn (JourneyBooking $booking): array => $booking->original_price_breakdown, $bookings);
        app(RecordJourneyCustomerCollection::class)->handle($bookings[0], $admin, ['amount' => '400.00', 'received_by' => 'company']);
        $departure = app(CreateJourneyDeparture::class)->handle($admin, $journey, $date);
        foreach ($bookings as $booking) {
            app(AssignBookingToDeparture::class)->handle($admin, $departure->fresh(), $booking);
        }
        $driver = Driver::factory()->create(['passenger_capacity' => 8]);
        $guide = TourGuide::factory()->create();
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $admin, $driver, ['fee_amount' => '8500.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $admin, $guide, ['fee_amount' => '2400.00']);
        $estimate = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('1200.00', $estimate->revenueUsd);
        $this->assertSame('36000.00', $estimate->estimatedCostEgp);
        $this->assertSame('720.00', $estimate->estimatedCostUsd());
        $this->assertSame('480.00', $estimate->estimatedProfitUsd());
        $this->assertNull($estimate->actualProfitUsd());
        $this->assertSame(8, $departure->fresh()->passengerCount());
        $this->assertSame('microbus', $departure->fresh()->operationalVehicle()->value);
        $this->assertTrue(app(JourneyDepartureReadiness::class)->isReady($departure->fresh()));
        $this->travelTo(Carbon::parse($date.' 16:00:00', 'Africa/Cairo'));
        app(CompleteJourneyDeparture::class)->handle($admin, $departure->fresh());
        $this->assertContains($departure->id, app(JourneyOperationalQueries::class)->unresolvedExpenses(JourneyDeparture::query(), true)->pluck('id')->all());
        foreach ([['item_permits', '19200.00'], ['item_meals', '3200.00'], [null, '150.00']] as [$key, $amount]) {
            app(RecordDepartureExpense::class)->handle($departure->fresh(), $admin, [
                'item_key' => $key, 'label' => $key === null ? 'TEST ONLY additional cost' : null,
                'status' => 'incurred', 'amount_egp' => $amount, 'incurred_on' => $date,
            ]);
        }
        $actual = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('33450.00', $actual->actualCostEgp());
        $this->assertSame('669.00', $actual->actualCostUsd());
        $this->assertSame('531.00', $actual->actualProfitUsd());
        $this->assertSame('-2550.00', $actual->costVarianceEgp());
        app(RecordJourneyCustomerCollection::class)->handle($bookings[1]->fresh(), $admin, ['amount' => '300.00', 'received_by' => 'driver', 'driver_id' => $driver->id]);
        app(RecordDriverCashHandover::class)->handle($driver, $admin, ['amount_usd' => '200.00']);
        $this->assertSame('100.00', app(DriverLedger::class)->balances($driver)->companyReceivable);
        $this->assertSame('8500.00', app(DriverLedger::class)->balances($driver)->journeyTransportationPayableEgp);
        app(RecordTransportationFeePayment::class)->handle($departure->fresh(), $admin);
        app(RecordTourGuidePayment::class)->handle($departure->fresh(), $admin);
        $this->assertSame('0.00', app(DriverLedger::class)->balances($driver)->journeyTransportationPayableEgp);
        $this->assertSame('100.00', app(DriverLedger::class)->balances($driver)->companyReceivable);
        $this->assertSame('33450.00', app(JourneyDepartureCosting::class)->for($departure->fresh())->actualCostEgp());
        $this->assertSame('531.00', app(JourneyDepartureCosting::class)->for($departure->fresh())->actualProfitUsd());
        $this->assertSame('400.00', $bookings[0]->fresh()->collectedAmount());
        $this->assertSame('300.00', $bookings[1]->fresh()->collectedAmount());
        $this->assertSame('200.00', $bookings[0]->fresh()->outstandingCustomerAmount());
        $this->assertSame('300.00', $bookings[1]->fresh()->outstandingCustomerAmount());
        foreach ($bookings as $index => $booking) {
            $this->assertSame('completed', $booking->fresh()->status->value);
            $this->assertSame($originalQuotes[$index], $booking->fresh()->original_price_breakdown);
        }
        $frozen = $departure->fresh()->estimate_snapshot;
        $items = $journey->operating_cost_items;
        $items[0]['label'] = ['en' => 'Renamed current permits'];
        $items[0]['cost_egp'] = '9999.00';
        $journey->forceFill(['microbus_cost_egp' => '19000.00', 'operating_cost_items' => $items])->save();
        $this->configureExchangeRate('70.0000');
        $this->assertSame($frozen, $departure->fresh()->estimate_snapshot);
        $this->assertSame('50.0000', $departure->fresh()->reporting_egp_per_usd);
        $historical = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('36000.00', $historical->estimatedCostEgp);
        $this->assertSame('531.00', $historical->actualProfitUsd());
        Notification::assertNothingSent();
    }
}
