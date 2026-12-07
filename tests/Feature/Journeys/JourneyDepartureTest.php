<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\RemoveBookingFromDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Journeys\Concerns\ConfiguresJourneyExpenses;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Merging Group bookings onto one departure: which merges are allowed, what
 * they cost, and what they must never touch.
 *
 * The last of those is the point of the whole feature and is asserted in
 * almost every test here: merging changes what the operation PAYS and never
 * what a customer OWES. If a merge could move a price, the operation could
 * not merge without asking eight people first.
 */
class JourneyDepartureTest extends TestCase
{
    use ConfiguresJourneyExpenses, RecordsJourneyBookings, RefreshDatabase;

    private string $travelDate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        $this->travelDate = now()->addDays(21)->toDateString();
    }

    private function departureFor(Journey $journey, ?string $date = null): JourneyDeparture
    {
        return app(CreateJourneyDeparture::class)->handle(
            $this->journeyAdmin(),
            $journey,
            $date ?? $this->travelDate,
        );
    }

    /** A Group booking on this journey and date, priced by the cost model. */
    private function groupBooking(Journey $journey, int $adults, ?string $date = null, array $children = []): JourneyBooking
    {
        return app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Party of '.($adults + count($children)),
            'phone_country_code' => '+20',
            'phone_number' => '10'.fake()->numerify('########'),
            'travel_date' => $date ?? $this->travelDate,
            'booking_type' => JourneyBookingType::Group->value,
            'adults_count' => $adults,
            'children' => $children,
        ], $this->journeyAdmin());
    }

    private function privateBooking(Journey $journey, int $adults = 2): JourneyBooking
    {
        return app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Private party',
            'phone_country_code' => '+20',
            'phone_number' => '10'.fake()->numerify('########'),
            'travel_date' => $this->travelDate,
            'booking_type' => JourneyBookingType::Private->value,
            'adults_count' => $adults,
        ], $this->journeyAdmin());
    }

    private function assign(JourneyDeparture $departure, JourneyBooking $booking): JourneyDeparture
    {
        return app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure, $booking);
    }

    // ── Merging ──────────────────────────────────────────────────────────

    public function test_two_bookings_of_four_merge_into_one_microbus_of_eight(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);

        $a = $this->groupBooking($journey, 4);
        $b = $this->groupBooking($journey, 4);

        $this->assign($departure, $a);
        $departure = $this->assign($departure, $b);

        $this->assertSame(8, $departure->passengerCount());
        $this->assertSame(VehicleCategory::Microbus, $departure->operationalVehicle());
        $this->assertSame(8, $departure->vehicleCapacity());
        $this->assertFalse($departure->isVehicleUndersized());

        // Each customer still owes exactly what they were quoted for a party
        // of four: $150 an adult, $600 the booking. Sharing a van did not
        // make either booking cheaper or dearer.
        $this->assertSame('600.00', $a->fresh()->original_price_amount);
        $this->assertSame('600.00', $b->fresh()->original_price_amount);
        $this->assertSame('150.00', $a->fresh()->original_base_adult_price);
    }

    public function test_four_plus_five_becomes_nine_and_upgrades_to_the_minibus(): void
    {
        $journey = $this->journeyWithMinibus('14000.00');
        $departure = $this->departureFor($journey);

        $a = $this->groupBooking($journey, 4);
        $b = $this->groupBooking($journey, 5);

        $this->assign($departure, $a);
        // Four travellers need a microbus, derived from the party rather than
        // written down: nobody has hired anything yet.
        $this->assertSame(VehicleCategory::Microbus, $departure->fresh()->operationalVehicle());
        $this->assertNull($departure->fresh()->vehicle_category);

        $departure = $this->assign($departure->fresh(), $b);

        $this->assertSame(9, $departure->passengerCount());
        $this->assertSame(VehicleCategory::Minibus, $departure->operationalVehicle());
        $this->assertSame(16, $departure->vehicleCapacity());

        // And neither customer's price moved with the vehicle: they were
        // quoted $600 and $675 as independent bookings and still owe that.
        $this->assertSame('600.00', $a->fresh()->original_price_amount);
        $this->assertSame('675.00', $b->fresh()->original_price_amount);
    }

    /**
     * The decision an operator must see priced BEFORE they commit: the step
     * from eight to nine buys a bigger van, and the profit moves with it.
     */
    public function test_the_vehicle_upgrade_and_its_profit_impact_are_projected_before_the_merge(): void
    {
        $journey = $this->journeyWithMinibus('14000.00');
        $departure = $this->departureFor($journey);

        $this->assign($departure, $this->groupBooking($journey, 8));
        $joining = $this->groupBooking($journey, 4);

        $projection = app(JourneyDepartureCosting::class)->projectWith($departure->fresh(), $joining);

        $this->assertSame(8, $projection['passengers_before']);
        $this->assertSame(12, $projection['passengers_after']);
        $this->assertSame(VehicleCategory::Microbus, $projection['vehicle_before']);
        $this->assertSame(VehicleCategory::Minibus, $projection['vehicle_after']);
        $this->assertTrue($projection['vehicle_changes']);

        // Before: 8 travellers paying $113 each is $904, against a
        // microbus departure costing 36 000 EGP (= $720). Profit $184.
        $this->assertSame('184.00', $projection['profit_before']);

        // After: $904 + $600 = $1 504 revenue, against a minibus departure
        // for twelve — 14 000 + 3 000 + 12 x 3 000 = 53 000 EGP (= $1 060).
        // Profit $444. The bigger van costs more and earns more.
        $this->assertSame('1504.00', $projection['revenue_after']);
        $this->assertSame('444.00', $projection['profit_after']);
        $this->assertFalse($projection['loss_after']);

        // Nothing was written by asking.
        $this->assertSame(8, $departure->fresh()->passengerCount());
        $this->assertNull($joining->fresh()->journey_departure_id);
    }

    // ── Refusals ─────────────────────────────────────────────────────────

    public function test_a_merge_beyond_sixteen_travellers_is_refused(): void
    {
        $journey = $this->journeyWithMinibus();
        $departure = $this->departureFor($journey);

        $this->assign($departure, $this->groupBooking($journey, 12));
        $tooMany = $this->groupBooking($journey, 5);

        $this->expectException(JourneyDepartureException::class);
        $this->assign($departure->fresh(), $tooMany);
    }

    public function test_a_booking_for_a_different_journey_cannot_be_merged(): void
    {
        $journey = $this->publishedJourney();
        $other = Journey::factory()->withOperatingCosts()->create();

        $departure = $this->departureFor($journey);
        $foreign = $this->groupBooking($other, 4);

        $this->expectException(JourneyDepartureException::class);
        $this->assign($departure, $foreign);
    }

    public function test_a_booking_travelling_on_a_different_date_cannot_be_merged(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);
        $otherDay = $this->groupBooking($journey, 4, now()->addDays(22)->toDateString());

        $this->expectException(JourneyDepartureException::class);
        $this->assign($departure, $otherDay);
    }

    /**
     * A private booking's own van is ordinary; sharing it is not.
     *
     * The old form of this test refused a private booking from any departure
     * at all, which made a private operation impossible to represent: every
     * booking needs a departure now, because the driver, the guide and their
     * fees belong to the operation. One booking alone on a departure IS the
     * standalone private operation — no separate data model for it. What
     * stays refused, and is what the customer actually bought, is putting
     * somebody else in that van without a person recording why.
     */
    public function test_a_private_booking_gets_its_own_van_and_is_not_silently_shared(): void
    {
        $journey = $this->publishedJourney();
        $exclusive = $this->departureFor($journey);
        $private = $this->privateBooking($journey, 2);

        // Scenario A: the standalone operation.
        $this->assign($exclusive, $private);

        $this->assertSame($exclusive->getKey(), $private->fresh()->journey_departure_id);
        $this->assertTrue($exclusive->fresh()->isExclusivePrivate());
        $this->assertNull($private->fresh()->shared_departure_authorized_at);

        // Nobody else joins that van unexplained.
        try {
            $this->assign($exclusive->fresh(), $this->groupBooking($journey, 4));
            $this->fail('A group booking joined a private customer\'s van.');
        } catch (JourneyDepartureException) {
            $this->assertSame(2, $exclusive->fresh()->passengerCount());
        }

        // And the private customer is not quietly put on somebody else's.
        $shared = $this->departureFor($journey);
        $this->assign($shared, $this->groupBooking($journey, 4));

        try {
            $this->assign($shared->fresh(), $this->privateBooking($journey, 2));
            $this->fail('A private booking was shared without authorization.');
        } catch (JourneyDepartureException) {
            $this->assertSame(4, $shared->fresh()->passengerCount());
        }
    }

    public function test_a_booking_already_on_a_departure_cannot_be_assigned_to_a_second(): void
    {
        $journey = $this->publishedJourney();
        $first = $this->departureFor($journey);
        $second = $this->departureFor($journey);
        $booking = $this->groupBooking($journey, 4);

        $this->assign($first, $booking);

        try {
            $this->assign($second, $booking->fresh());
            $this->fail('A booking was assigned to two departures.');
        } catch (JourneyDepartureException) {
            // Expected: reassignment is removal then assignment, explicitly.
        }

        $this->assertSame($first->getKey(), $booking->fresh()->journey_departure_id);
        $this->assertSame(0, $second->fresh()->passengerCount());
    }

    public function test_a_cancelled_booking_cannot_be_assigned(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);
        $booking = $this->groupBooking($journey, 4);

        app(CancelJourneyBooking::class)->handle($booking, $this->journeyAdmin(), 'Customer changed plans.');

        $this->expectException(JourneyDepartureException::class);
        $this->assign($departure, $booking->fresh());
    }

    public function test_a_cancelled_departure_accepts_no_more_assignments(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);

        app(UpdateJourneyDeparture::class)->setStatus(
            $this->journeyAdmin(),
            $departure,
            JourneyDepartureStatus::Cancelled,
            'Vehicle unavailable.',
        );

        $this->expectException(JourneyDepartureException::class);
        $this->assign($departure->fresh(), $this->groupBooking($journey, 4));
    }

    public function test_a_departure_cannot_be_created_for_a_past_date(): void
    {
        $this->expectException(JourneyDepartureException::class);

        app(CreateJourneyDeparture::class)->handle(
            $this->journeyAdmin(),
            $this->publishedJourney(),
            now()->subDay()->toDateString(),
        );
    }

    public function test_an_administrator_without_the_assign_permission_is_refused(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);
        $booking = $this->groupBooking($journey, 4);

        // Holds the departures view and create rights, not assign.
        $limited = $this->adminWith('journey_departures.view', 'journey_departures.create');

        $this->expectException(JourneyDepartureException::class);
        app(AssignBookingToDeparture::class)->handle($limited, $departure, $booking);
    }

    // ── Concurrency ──────────────────────────────────────────────────────

    /**
     * Two assignments racing for the last seats.
     *
     * The capacity check reads the party from rows locked FOR UPDATE inside
     * the transaction, so the second assignment sees the first one's write
     * and fails the check it would otherwise have passed. Simulated here by
     * assigning in sequence after both callers have already decided to —
     * which is the state the lock produces.
     */
    public function test_concurrent_assignments_cannot_over_fill_a_departure(): void
    {
        $journey = $this->journeyWithMinibus();
        $departure = $this->departureFor($journey);

        $this->assign($departure, $this->groupBooking($journey, 9));

        // Two administrators each hold a stale copy showing nine on board and
        // seven seats free, and each tries to add four.
        $stale = JourneyDeparture::query()->findOrFail($departure->getKey());
        $first = $this->groupBooking($journey, 4);
        $second = $this->groupBooking($journey, 4);

        $this->assign($stale, $first);

        try {
            $this->assign($stale, $second);
            $this->fail('A seventeen-traveller departure was allowed.');
        } catch (JourneyDepartureException) {
            // Expected: the recount under the lock caught it.
        }

        $this->assertSame(13, $departure->fresh()->passengerCount());
        $this->assertNull($second->fresh()->journey_departure_id);
    }

    // ── Removal and cancellation ─────────────────────────────────────────

    public function test_removing_a_booking_recalculates_the_departure_and_leaves_its_price_alone(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);

        $a = $this->groupBooking($journey, 4);
        $b = $this->groupBooking($journey, 4);
        $this->assign($departure, $a);
        $this->assign($departure->fresh(), $b);

        // The administrator records the van they hired for the eight.
        app(UpdateJourneyDeparture::class)->setVehicle(
            $this->journeyAdmin(),
            $departure->fresh(),
            VehicleCategory::Minibus,
        );

        $departure = app(RemoveBookingFromDeparture::class)
            ->handle($this->journeyAdmin(), $departure->fresh(), $b->fresh());

        $this->assertSame(4, $departure->passengerCount());
        $this->assertNull($b->fresh()->journey_departure_id);
        // The customer's price and status are untouched by being moved off a
        // van, and so is the vehicle the operation already hired.
        $this->assertSame('600.00', $b->fresh()->original_price_amount);
        $this->assertSame('pending', $b->fresh()->status->value);
        // The van the operation actually hired is not un-booked by a removal:
        // that is a conversation with a supplier, not an inference from a
        // head count.
        $this->assertSame(VehicleCategory::Minibus, $departure->vehicle_category);

        // And the removed booking can now join another departure.
        $other = $this->departureFor($journey);
        $this->assign($other, $b->fresh());
        $this->assertSame(4, $other->fresh()->passengerCount());
    }

    public function test_cancelling_an_assigned_booking_flags_the_departure_for_review_without_rearranging_it(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);

        $a = $this->groupBooking($journey, 4);
        $b = $this->groupBooking($journey, 4);
        $this->assign($departure, $a);
        $this->assign($departure->fresh(), $b);

        app(CancelJourneyBooking::class)->handle($b->fresh(), $this->journeyAdmin(), 'Customer cancelled.');

        $departure = $departure->fresh();

        // Flagged for a person, not rearranged by the application.
        $this->assertTrue($departure->needsReview());
        $this->assertStringContainsString($b->reference, (string) $departure->review_reason);
        $this->assertSame(JourneyDepartureStatus::Planned, $departure->status);
        // Nothing was rearranged: no vehicle was written, and the derived one
        // simply follows the party that is still coming.
        $this->assertNull($departure->vehicle_category);
        $this->assertSame(VehicleCategory::Microbus, $departure->operationalVehicle());

        // The cancelled party stops counting toward the van and the revenue,
        // but stays attached so the history is readable.
        $this->assertSame(4, $departure->passengerCount());
        $this->assertSame(2, $departure->bookings->count());
        $this->assertSame(1, $departure->eligibleBookings()->count());
        $this->assertSame($departure->getKey(), $b->fresh()->journey_departure_id);
    }

    // ── Departure economics ──────────────────────────────────────────────

    public function test_the_departure_pays_for_one_vehicle_and_one_guide_however_many_bookings_are_on_it(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);

        $this->assign($departure, $this->groupBooking($journey, 4));
        $this->assign($departure->fresh(), $this->groupBooking($journey, 4));

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertSame(8, $economics->passengerCount);
        $this->assertSame(2, $economics->bookingCount);
        // One microbus (9 000) + one guide (3 000) + 8 x 3 000 per head.
        // NOT two microbuses and two guides, which is the whole point.
        $this->assertSame('36000.00', $economics->estimatedCostEgp);
        $this->assertSame('720.00', $economics->estimatedCostUsd());
        // Two bookings of four at $600 each.
        $this->assertSame('1200.00', $economics->revenueUsd);
        $this->assertSame('480.00', $economics->estimatedProfitUsd());
        $this->assertFalse($economics->isLossMaking());
    }

    public function test_a_departure_with_no_configured_costs_reports_that_it_cannot_be_estimated(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);
        $this->assign($departure, $this->groupBooking($journey, 4));

        // The vehicle's cost is taken back out after the bookings were
        // taken: the one cost a departure cannot be estimated without.
        $journey->forceFill(['microbus_cost_egp' => null])->save();

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        // Null rather than zero: a departure costed at nothing would show a
        // spectacular profit and an operator would act on it.
        $this->assertNull($economics->estimatedCostEgp);
        $this->assertNull($economics->estimatedProfitUsd());
        $this->assertFalse($economics->isEstimable());
        $this->assertFalse($economics->isLossMaking());
        // Revenue is historical and unaffected.
        $this->assertSame('600.00', $economics->revenueUsd);
    }

    public function test_realised_costs_are_recorded_beside_the_estimate_and_never_instead_of_it(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);
        $this->assign($departure, $this->groupBooking($journey, 4));

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertNull($economics->actualCostEgp());
        $this->assertFalse($economics->hasActualCosts());

        // Crewed, because the realised cost below counts the day's two
        // agreed EGP fees once each. The transportation fee already covers
        // the van, so no expense line may name it.
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '20.00']);
        app(AssignTourGuide::class)->handle($departure->fresh(), $this->journeyAdmin(), TourGuide::factory()->create(), ['fee_amount' => '40.00']);

        // Entered against the budgeted items they answer, which is what
        // makes the realised side comparable with the budget line by line —
        // and what lets the departure say its actual cost is complete.
        $this->recordDepartureExpense($departure->fresh(), 'Site permits', '10000.00', [
            'item_key' => 'item_permits',
            'egp_per_usd' => '50.0000',
            'notes' => 'One permit was cheaper off season.',
        ]);
        $this->recordDepartureExpense($departure->fresh(), 'Meals', '2200.00', ['item_key' => 'item_meals']);

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        // Every real cost once: 12 200 of recorded expenses plus the two
        // agreed fees, 60. Neither the vehicle nor the guide appears twice.
        $this->assertSame('12200.00', $departure->fresh()->actualExpensesEgp());
        $this->assertSame('60.00', $economics->obligationsEgp());
        $this->assertSame('12260.00', $economics->actualCostEgp());
        $this->assertSame('245.20', $economics->actualCostUsd());
        // Both figures survive: the estimate is still the estimate.
        $this->assertSame('24000.00', $economics->estimatedCostEgp);
        $this->assertSame('354.80', $economics->actualProfitUsd());
        $this->assertSame('120.00', $economics->estimatedProfitUsd());
    }

    public function test_a_loss_making_departure_is_flagged_without_anything_being_repriced(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);

        // A party of four where two are under five: four seats, four permits
        // and four lunches bought, two and a half fares paid.
        $booking = $this->groupBooking($journey, 2, children: [['age' => 3], ['age' => 2]]);
        $this->assign($departure, $booking);

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertSame(4, $economics->passengerCount);
        $this->assertSame('300.00', $economics->revenueUsd);
        $this->assertSame('480.00', $economics->estimatedCostUsd());
        $this->assertSame('-180.00', $economics->estimatedProfitUsd());
        $this->assertTrue($economics->isLossMaking());

        // The customer's price is exactly what they were quoted. A warning is
        // not a repricing.
        $this->assertSame('300.00', $booking->fresh()->original_price_amount);
    }

    public function test_a_departure_carrying_a_legacy_priced_booking_says_so(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);
        $booking = $this->groupBooking($journey, 4);

        // A booking from before the cost model: no snapshot columns. Nothing
        // backfills these, so the screens have to read null as "legacy".
        $booking->forceFill([
            'pricing_model_version' => null,
            'egp_per_usd_used' => null,
            'operating_cost_egp' => null,
            'operating_cost_usd' => null,
        ])->save();

        $this->assign($departure, $booking->fresh());

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertSame(1, $economics->legacyPricedBookingCount);
        $this->assertTrue($economics->hasLegacyPricedBookings());
        // Its stored total is still counted as revenue, as stored.
        $this->assertSame('600.00', $economics->revenueUsd);
    }

    // ── Vehicle changes ──────────────────────────────────────────────────

    public function test_an_administrator_may_record_a_larger_vehicle_but_not_a_smaller_one(): void
    {
        $journey = $this->journeyWithMinibus();
        $departure = $this->departureFor($journey);
        $this->assign($departure, $this->groupBooking($journey, 12));

        // Smaller than the party on board: refused.
        try {
            app(UpdateJourneyDeparture::class)->setVehicle(
                $this->journeyAdmin(),
                $departure->fresh(),
                VehicleCategory::Microbus,
            );
            $this->fail('A twelve-traveller party was put in an eight-seat microbus.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        // A private car on a shared departure: refused for a different reason.
        try {
            app(UpdateJourneyDeparture::class)->setVehicle(
                $this->journeyAdmin(),
                $departure->fresh(),
                VehicleCategory::PrivateCar,
            );
            $this->fail('A shared departure was given a private car.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        // Nothing was recorded by either refusal, and the departure still
        // reports the vehicle its twelve travellers need.
        $this->assertNull($departure->fresh()->vehicle_category);
        $this->assertSame(VehicleCategory::Minibus, $departure->fresh()->operationalVehicle());
    }

    public function test_a_merge_past_a_recorded_vehicles_capacity_flags_it_rather_than_changing_it(): void
    {
        $journey = $this->journeyWithMinibus();
        $departure = $this->departureFor($journey);

        $this->assign($departure, $this->groupBooking($journey, 8));
        // The administrator has deliberately recorded the microbus.
        app(UpdateJourneyDeparture::class)->setVehicle($this->journeyAdmin(), $departure->fresh(), VehicleCategory::Microbus);

        $this->assign($departure->fresh(), $this->groupBooking($journey, 4));

        $departure = $departure->fresh();

        // Their choice stands, and the problem is reported rather than
        // silently corrected behind them.
        $this->assertSame(VehicleCategory::Microbus, $departure->vehicle_category);
        $this->assertTrue($departure->isVehicleUndersized());
        $this->assertTrue($departure->needsReview());

        $warnings = app(JourneyDepartureCosting::class)->for($departure)->warnings;
        $this->assertNotEmpty($warnings);
    }

    public function test_the_change_history_records_every_merge_with_its_profit_impact(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureFor($journey);
        $booking = $this->groupBooking($journey, 4);

        $this->assign($departure, $booking);

        $activity = $departure->fresh()->activities()
            ->where('description', 'journey_departure.booking_assigned')
            ->firstOrFail();

        $this->assertSame($booking->reference, $activity->properties['booking_reference']);
        $this->assertSame(0, $activity->properties['passengers_before']);
        $this->assertSame(4, $activity->properties['passengers_after']);
        $this->assertSame('microbus', $activity->properties['vehicle_after']);
        // The figures as they stood when the decision was made, not as they
        // would be recomputed today.
        $this->assertSame('120.00', $activity->properties['estimated_profit_after']);
    }
}
