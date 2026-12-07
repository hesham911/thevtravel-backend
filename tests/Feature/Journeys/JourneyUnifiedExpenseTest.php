<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\CreateJourneyBooking;
use App\Actions\Journeys\CreateJourneyDeparture;
use App\Actions\Journeys\RecordDepartureExpense;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\RecordTransportationFeePayment;
use App\Enums\ContentStatus;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Journeys\JourneyDepartureReadiness;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Support\Pricing\Egp;
use Database\Factories\JourneyFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * One departure's expenses, entered once and counted once.
 *
 * The defect these tests exist for: the expenses of a single morning were
 * entered in three unrelated places, the same money could be recorded twice,
 * and an expense nobody remembered simply never appeared — so the actual
 * profit was reported as though that cost did not exist. The guide was
 * expected on every journey whether or not one went, and a journey that ran
 * with a driver alone could not have its financial report finished without
 * somebody inventing a guide fee of zero.
 *
 * There are exactly two expense contexts in this business: what a journey is
 * BUDGETED to cost, configured once on the journey, and what one DEPARTURE
 * really cost. Everything below is about the second being reconciled against
 * the first, in one place, with nothing missing and nothing twice.
 *
 * The journey fixture (publishedJourney) budgets:
 *   microbus          9 000 EGP   the vehicle AND its driver, one amount
 *   item_permits      2 500 EGP   per traveller
 *   item_meals          500 EGP   per traveller
 *   item_guide        3 000 EGP   per departure, and IS the guide service
 */
class JourneyUnifiedExpenseTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private string $travelDate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        $this->travelDate = now()->addDays(20)->toDateString();
    }

    // ── Every applicable expense, once ───────────────────────────────────

    public function test_the_reconciliation_offers_every_applicable_expense_once_and_shares_the_departure_lines(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureWithTwoGroupsOfFour($journey);

        $lines = app(JourneyDepartureReconciliation::class)->lines($departure->fresh());
        $keys = array_column($lines, 'key');

        // One line per real cost: the transportation fee, the two
        // per-traveller expenses and the guide. Not one per booking.
        $this->assertSame(
            [JourneyDepartureReconciliation::TRANSPORTATION, 'item_permits', 'item_meals', 'item_guide'],
            $keys,
        );
        $this->assertSame(array_unique($keys), $keys);

        $byKey = array_column($lines, null, 'key');
        // Per traveller, so eight of each across the two bookings — folded
        // into ONE line, because the office pays for the permits once and
        // enters one figure.
        $this->assertSame(8, $byKey['item_permits']['quantity']);
        $this->assertSame('20000.00', $byKey['item_permits']['estimated_egp']);
        $this->assertSame(8, $byKey['item_meals']['quantity']);
        $this->assertSame('4000.00', $byKey['item_meals']['estimated_egp']);
        // Bought once for the van however many bookings share it.
        $this->assertTrue($byKey['item_guide']['shared']);
        $this->assertSame(1, $byKey['item_guide']['quantity']);
        $this->assertSame('3000.00', $byKey['item_guide']['estimated_egp']);
        // The estimated transportation budget is the configured vehicle
        // cost, and it covers the vehicle AND the driver.
        $this->assertSame('9000.00', $byKey[JourneyDepartureReconciliation::TRANSPORTATION]['estimated_egp']);
    }

    public function test_an_expense_nobody_entered_is_a_visible_gap_rather_than_an_absence(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);
        $this->recordDepartureExpense($departure->fresh(), 'Attraction permits', '20000.00', [
            'item_key' => 'item_permits',
            'egp_per_usd' => '50.0000',
        ]);

        $reconciliation = app(JourneyDepartureReconciliation::class);
        $unresolved = array_column($reconciliation->unresolved($departure->fresh()), 'key');

        // The meals were budgeted and nobody has said anything about them.
        // The line is still there, in the state `missing`.
        $this->assertSame(['item_meals'], $unresolved);
        $this->assertFalse($reconciliation->isComplete($departure->fresh()));

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        // And the actual cost is NOT presented as a finished figure that
        // happens to leave the meals out.
        $this->assertTrue($economics->hasUnresolvedExpenses);
        $this->assertNull($economics->actualCostEgp());
        $this->assertNull($economics->actualProfitUsd());
        $this->assertFalse($economics->isFinanciallyComplete());
        $this->assertContains('unresolved_expenses', $economics->completeness());
        $this->assertContains('Lunch', $economics->unresolvedExpenseLabels);

        // Answered, and only then is the total a number.
        $this->recordDepartureExpense($departure->fresh(), 'Lunch', '4000.00', ['item_key' => 'item_meals']);
        $settled = app(JourneyDepartureCosting::class)->for($departure->fresh());

        $this->assertTrue(app(JourneyDepartureReconciliation::class)->isComplete($departure->fresh()));
        // 8 500 transportation + 2 400 guide + 24 000 of expenses.
        $this->assertSame('34900.00', $settled->actualCostEgp());
        $this->assertTrue($settled->isFinanciallyComplete());
    }

    public function test_the_four_states_of_knowledge_are_distinguished(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);

        // Opened and not established: a known open question, not an
        // oversight and not a zero.
        $this->recordDepartureExpense($departure->fresh(), 'Attraction permits', null, [
            'item_key' => 'item_permits',
            'egp_per_usd' => '50.0000',
        ]);
        // Used, and it cost nothing.
        $this->recordDepartureExpense($departure->fresh(), 'Lunch', '0.00', ['item_key' => 'item_meals']);
        // Not used at all, which is a different fact.
        $this->recordDepartureExpense($departure->fresh(), 'Boat hire', null, [
            'status' => ActualExpenseStatus::NotIncurred,
        ]);

        $byKey = [];

        foreach (app(JourneyDepartureReconciliation::class)->lines($departure->fresh()) as $line) {
            $byKey[$line['label']] = $line['state'];
        }

        $this->assertSame(JourneyDepartureReconciliation::PENDING, $byKey['Attraction permits']);
        $this->assertSame(JourneyDepartureReconciliation::CONFIRMED_ZERO, $byKey['Lunch']);
        $this->assertSame(JourneyDepartureReconciliation::NOT_INCURRED, $byKey['Boat hire']);
        // Nothing has been entered against the guide's fee on this fixture's
        // sibling below; here it is agreed, so it reads as entered.
        $this->assertSame(JourneyDepartureReconciliation::INCURRED, $byKey['Tour guide']);

        // A single unestablished line is enough to keep the total unknown.
        $this->assertNull(app(JourneyDepartureCosting::class)->for($departure->fresh())->actualCostEgp());
    }

    public function test_an_unplanned_expense_belongs_to_the_same_list_with_no_estimate(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);
        $this->recordDepartureExpense($departure->fresh(), 'Boat hire', '1000.00', ['egp_per_usd' => '50.0000']);

        $lines = app(JourneyDepartureReconciliation::class)->lines($departure->fresh());
        $boat = collect($lines)->firstWhere('label', 'Boat hire');

        $this->assertNotNull($boat);
        $this->assertFalse($boat['planned']);
        // No estimate, not an estimate of nothing: the budget did not
        // foresee this cost.
        $this->assertNull($boat['estimated_egp']);
        $this->assertNull($boat['variance_egp']);
        $this->assertSame('1000.00', $boat['actual_egp']);
    }

    // ── Nothing is entered twice ─────────────────────────────────────────

    public function test_the_guide_fee_cannot_also_be_recorded_as_an_expense(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);

        $this->expectException(JourneyDepartureException::class);
        $this->expectExceptionMessage(__('admin.journey_departure_expenses.error_settled_as_obligation'));

        // The same 2 400 EGP the guide was agreed, entered a second time as
        // an expense. Refused, not warned about.
        app(RecordDepartureExpense::class)->handle($departure->fresh(), $this->journeyAdmin(), [
            'item_key' => 'item_guide',
            'label' => 'Tour guide',
            'status' => ActualExpenseStatus::Incurred,
            'amount_egp' => '2400.00',
            'egp_per_usd' => '50.0000',
        ]);
    }

    public function test_neither_obligation_is_offered_as_an_enterable_expense(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);

        $options = app(JourneyDepartureReconciliation::class)->enterableItemOptions($departure->fresh());

        // What is outstanding, and only that: the administrator picks from
        // what this departure still owes a figure for rather than retyping
        // the journey's configuration.
        $this->assertSame(['item_permits' => 'Attraction permits', 'item_meals' => 'Lunch'], $options);
        $this->assertArrayNotHasKey('item_guide', $options);
        $this->assertArrayNotHasKey(JourneyDepartureReconciliation::TRANSPORTATION, $options);
    }

    public function test_a_recorded_expense_is_not_offered_for_entry_again(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);
        $this->recordDepartureExpense($departure->fresh(), 'Attraction permits', '20000.00', [
            'item_key' => 'item_permits',
            'egp_per_usd' => '50.0000',
        ]);

        $this->assertSame(
            ['item_meals' => 'Lunch'],
            app(JourneyDepartureReconciliation::class)->enterableItemOptions($departure->fresh()),
        );
    }

    public function test_paying_a_provider_settles_the_obligation_and_adds_no_expense(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);
        $this->recordDepartureExpense($departure->fresh(), 'Attraction permits', '20000.00', [
            'item_key' => 'item_permits',
            'egp_per_usd' => '50.0000',
        ]);
        $this->recordDepartureExpense($departure->fresh(), 'Lunch', '4000.00', ['item_key' => 'item_meals']);

        $before = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $expensesBefore = $departure->fresh()->expenses()->count();

        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());
        app(RecordTransportationFeePayment::class)->handle($departure->fresh(), $this->journeyAdmin(), []);
        app(RecordTourGuidePayment::class)->handle($departure->fresh(), $this->journeyAdmin(), []);

        $after = app(JourneyDepartureCosting::class)->for($departure->fresh());

        // A payment is evidence that an obligation was discharged, not a
        // second cost. The cost side is identical afterwards.
        $this->assertSame($expensesBefore, $departure->fresh()->expenses()->count());
        $this->assertSame($before->actualCostEgp(), $after->actualCostEgp());
        $this->assertSame('34900.00', $after->actualCostEgp());
    }

    // ── The guide is conditional ─────────────────────────────────────────

    public function test_a_journey_without_a_guide_owes_no_guide_fee_and_still_completes(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->withoutGuideService()->create([
            'status' => ContentStatus::Published,
        ]);
        $this->configureExchangeRate();
        $departure = $this->departureWithOneGroupOfFour($journey);
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '8500.00']);
        $this->recordDepartureExpense($departure->fresh(), 'Attraction permits', '10000.00', [
            'item_key' => 'item_permits',
            'egp_per_usd' => '50.0000',
        ]);
        $this->recordDepartureExpense($departure->fresh(), 'Lunch', '2000.00', ['item_key' => 'item_meals']);

        $this->assertFalse($departure->fresh()->requiresGuideService());

        $reconciliation = app(JourneyDepartureReconciliation::class);
        $keys = array_column($reconciliation->lines($departure->fresh()), 'key');

        // No guide line at all: not a line reading zero, and not a gap.
        $this->assertNotContains('item_guide', $keys);
        $this->assertTrue($reconciliation->isComplete($departure->fresh()));

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertFalse($economics->hasUnagreedObligations());
        // The obligation is the transportation fee alone.
        $this->assertSame('8500.00', $economics->obligationsEgp());
        $this->assertSame('20500.00', $economics->actualCostEgp());
        $this->assertTrue($economics->isFinanciallyComplete());
        $this->assertNotContains('guide_fee', $economics->completeness());

        // No guide may be put on it, and no zero fee is recorded anywhere.
        $this->assertNull($departure->fresh()->agreed_guide_fee_egp);
        $this->assertNull($departure->fresh()->tour_guide_id);

        // And the morning can be closed, which is the point: a journey with
        // no guide used to wait for a fee nobody would ever agree.
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());
        $this->assertTrue($departure->fresh()->isCompleted());
        $this->assertNull($departure->fresh()->agreed_guide_fee_egp);
    }

    public function test_a_guide_cannot_be_assigned_where_the_journey_has_no_guide_service(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->withoutGuideService()->create();
        $this->configureExchangeRate();
        $departure = $this->departureWithOneGroupOfFour($journey);

        $this->expectException(JourneyDepartureException::class);
        $this->expectExceptionMessage(__('admin.journey_departures.error_guide_service_not_applicable'));

        app(AssignTourGuide::class)->handle(
            $departure->fresh(),
            $this->journeyAdmin(),
            TourGuide::factory()->create(),
            ['fee_amount' => '2400.00'],
        );
    }

    public function test_an_optional_guide_applies_only_to_the_departures_it_was_chosen_on(): void
    {
        $journey = Journey::factory()->withOperatingCosts()->withOptionalGuideService()->create();
        $this->configureExchangeRate();

        $without = $this->departureWithOneGroupOfFour($journey);
        $this->assertFalse($without->fresh()->requiresGuideService());
        $this->assertNotContains(
            'item_guide',
            array_column(app(JourneyDepartureReconciliation::class)->lines($without->fresh()), 'key'),
        );

        // The same journey, a party who chose the guide.
        $chose = $this->departureWithOneGroupOfFour($journey, ['item_guide'], now()->addDays(21)->toDateString());

        $this->assertTrue($chose->fresh()->requiresGuideService());
        $this->assertContains(
            'item_guide',
            array_column(app(JourneyDepartureReconciliation::class)->lines($chose->fresh()), 'key'),
        );
        // And it is a gap until the fee is agreed, because this departure
        // really does owe a guide.
        $this->assertTrue($chose->fresh()->hasUnagreedFees());
    }

    public function test_the_guide_service_is_identified_by_its_key_and_not_by_any_name(): void
    {
        $journey = $this->publishedJourney();
        $items = $journey->operating_cost_items;

        foreach ($items as $index => $item) {
            if ($item['key'] === 'item_guide') {
                // Renamed, and in another language. Identity is the key.
                $items[$index]['label'] = ['en' => 'Day leader', 'ar' => 'قائد اليوم'];
            }
        }

        // And an expense that IS called "guide" but is not the one the
        // journey nominated: a boat trip the guide happens to arrange.
        $items[] = JourneyFactory::expense('item_guide_boat', 'Guide boat hire', '700.00', 'per_departure');
        $journey->forceFill(['operating_cost_items' => $items])->save();

        $departure = $this->crewedDeparture($journey->fresh());
        $lines = array_column(app(JourneyDepartureReconciliation::class)->lines($departure->fresh()), null, 'key');

        // The renamed row is still the guide's service: read from the agreed
        // fee, and not enterable as an expense.
        $this->assertSame(JourneyDepartureReconciliation::SOURCE_GUIDE, $lines['item_guide']['source']);
        $this->assertSame('Day leader', $lines['item_guide']['label']);
        // The similarly named row is an ordinary expense.
        $this->assertSame(JourneyDepartureReconciliation::SOURCE_EXPENSE, $lines['item_guide_boat']['source']);
        $this->assertArrayHasKey(
            'item_guide_boat',
            app(JourneyDepartureReconciliation::class)->enterableItemOptions($departure->fresh()),
        );
    }

    // ── Combined transportation ──────────────────────────────────────────

    public function test_the_estimated_vehicle_budget_is_the_whole_transportation_service(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departureWithTwoGroupsOfFour($journey);
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '8500.00']);

        $line = collect(app(JourneyDepartureReconciliation::class)->lines($departure->fresh()))
            ->firstWhere('key', JourneyDepartureReconciliation::TRANSPORTATION);

        // 9 000 budgeted for the microbus and the man driving it; 8 500
        // actually agreed with him. A saving of 500, not a vehicle cost
        // with a wage still to come.
        $this->assertSame('9000.00', $line['estimated_egp']);
        $this->assertSame('8500.00', $line['actual_egp']);
        $this->assertSame('-500.00', $line['variance_egp']);
        $this->assertTrue($line['shared']);

        // Counted once for the departure, whatever the revenue or the number
        // of bookings: two bookings of four still owe one fee.
        $this->assertSame(2, $departure->fresh()->eligibleBookings()->count());
        $this->assertSame('8500.00', $departure->fresh()->agreedOperationalFeesEgp()['transportation']);
    }

    // ── Vehicle determination ────────────────────────────────────────────

    /** @return list<array{int, VehicleCategory}> */
    public static function partySizes(): array
    {
        return [
            [1, VehicleCategory::Microbus],
            [3, VehicleCategory::Microbus],
            [4, VehicleCategory::Microbus],
            [8, VehicleCategory::Microbus],
            [9, VehicleCategory::Minibus],
            [16, VehicleCategory::Minibus],
        ];
    }

    #[DataProvider('partySizes')]
    public function test_a_shared_party_of_this_size_gets_this_vehicle(int $travelers, VehicleCategory $expected): void
    {
        // The microbus seats up to eight whoever is in it; the minibus takes
        // nine to sixteen. A party of eight is a MICROBUS — the figure that
        // an earlier walkthrough got wrong.
        $this->assertSame($expected, VehicleCategory::forGroupSize($travelers));
        $this->assertTrue($expected->seats($travelers) || $travelers < $expected->minCapacity());
    }

    public function test_an_exclusive_private_party_keeps_its_own_car_up_to_three(): void
    {
        $journey = $this->publishedJourney();

        foreach ([1, 3] as $travelers) {
            $departure = app(CreateJourneyDeparture::class)->handle(
                $this->journeyAdmin(),
                $journey,
                now()->addDays(30 + $travelers)->toDateString(),
            );
            $booking = $this->bookingOn($journey, JourneyBookingType::Private, $travelers, $departure->departure_date->toDateString());
            app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure->fresh(), $booking);

            $this->assertSame(VehicleCategory::PrivateCar, $departure->fresh()->requiredVehicle());
        }
    }

    // ── Planning and readiness ───────────────────────────────────────────

    public function test_a_journey_may_run_more_than_one_departure_on_the_same_date(): void
    {
        $journey = $this->publishedJourney();

        $first = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $this->travelDate);
        $second = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $this->travelDate);

        // Two vans to Luxor on the same morning is an ordinary Tuesday, not
        // a mistake to refuse.
        $this->assertNotSame($first->getKey(), $second->getKey());
        $this->assertSame(2, JourneyDeparture::query()
            ->where('journey_id', $journey->getKey())
            ->whereDate('departure_date', $this->travelDate)
            ->count());
    }

    public function test_readiness_is_answerable_before_the_departure_runs(): void
    {
        $journey = $this->publishedJourney();
        $readiness = app(JourneyDepartureReadiness::class);

        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $this->travelDate);
        // Nobody on board, nobody to drive it: known now, not at completion.
        $gaps = $readiness->gaps($departure->fresh());
        $this->assertContains(__('admin.journey_departures.readiness_needs_bookings'), $gaps);
        $this->assertContains(__('admin.journey_departures.readiness_needs_driver'), $gaps);
        $this->assertContains(__('admin.journey_departures.readiness_needs_transportation_fee'), $gaps);
        $this->assertFalse($readiness->isReady($departure->fresh()));

        $booking = $this->bookingOn($journey, JourneyBookingType::Group, 4, $this->travelDate);
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure->fresh(), $booking);
        app(ConfirmJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin());
        app(AssignJourneyDriver::class)->handle($departure->fresh(), $this->journeyAdmin(), Driver::factory()->create(), ['fee_amount' => '8500.00']);

        // This journey includes a guide, so it is not ready without one.
        $this->assertContains(__('admin.journey_departures.readiness_needs_guide'), $readiness->gaps($departure->fresh()));

        app(AssignTourGuide::class)->handle($departure->fresh(), $this->journeyAdmin(), TourGuide::factory()->create(), ['fee_amount' => '2400.00']);

        $this->assertTrue($readiness->isReady($departure->fresh()));
        // Readiness is not the financial report: an expense nobody can know
        // yet does not stop the van going out, and stays unresolved.
        $this->assertFalse(app(JourneyDepartureReconciliation::class)->isComplete($departure->fresh()));
    }

    public function test_a_completed_departure_is_not_asked_whether_it_is_ready(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->crewedDeparture($journey);
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());

        // It is over, not unready: asking would put permanent warnings on
        // historical records.
        $this->assertFalse(app(JourneyDepartureReadiness::class)->applies($departure->fresh()));
    }

    // ── Historical integrity ─────────────────────────────────────────────

    public function test_a_driver_who_earned_a_frozen_fee_cannot_be_hard_deleted(): void
    {
        $journey = $this->publishedJourney();
        $driver = Driver::factory()->create();
        $departure = $this->crewedDeparture($journey, $driver);
        app(CompleteJourneyDeparture::class)->handle($this->journeyAdmin(), $departure->fresh());

        $this->assertSame($driver->getKey(), $departure->fresh()->completed_driver_id);
        $this->assertSame('8500.00', $departure->fresh()->transportation_fee_earned_egp);

        // The money does not stop being owed because a record was removed.
        $this->expectException(QueryException::class);
        $driver->forceDelete();
    }

    // ── Fixtures ─────────────────────────────────────────────────────────

    private function bookingOn(Journey $journey, JourneyBookingType $type, int $adults, string $date, array $options = []): JourneyBooking
    {
        return app(CreateJourneyBooking::class)->handle([
            'journey_id' => $journey->getKey(),
            'full_name' => 'Party of '.$adults,
            'phone_country_code' => '+20',
            'phone_number' => '10'.fake()->numerify('########'),
            'travel_date' => $date,
            'booking_type' => $type->value,
            'adults_count' => $adults,
            ...($options === [] ? [] : ['selected_options' => $options]),
        ], $this->journeyAdmin());
    }

    /** One group of four, assigned and confirmed. */
    private function departureWithOneGroupOfFour(Journey $journey, array $options = [], ?string $date = null): JourneyDeparture
    {
        $date ??= $this->travelDate;
        $departure = app(CreateJourneyDeparture::class)->handle($this->journeyAdmin(), $journey, $date);
        $booking = $this->bookingOn($journey, JourneyBookingType::Group, 4, $date, $options);
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure->fresh(), $booking);
        app(ConfirmJourneyBooking::class)->handle($booking->fresh(), $this->journeyAdmin());

        return $departure->fresh();
    }

    /** Two groups of four sharing one microbus — the merged case. */
    private function departureWithTwoGroupsOfFour(Journey $journey): JourneyDeparture
    {
        $departure = $this->departureWithOneGroupOfFour($journey);
        $second = $this->bookingOn($journey, JourneyBookingType::Group, 4, $this->travelDate);
        app(AssignBookingToDeparture::class)->handle($this->journeyAdmin(), $departure->fresh(), $second);
        app(ConfirmJourneyBooking::class)->handle($second->fresh(), $this->journeyAdmin());

        return $departure->fresh();
    }

    /** Two groups of four, a driver at 8 500 and a guide at 2 400. */
    private function crewedDeparture(Journey $journey, ?Driver $driver = null): JourneyDeparture
    {
        $departure = $this->departureWithTwoGroupsOfFour($journey);
        app(AssignJourneyDriver::class)->handle(
            $departure->fresh(),
            $this->journeyAdmin(),
            $driver ?? Driver::factory()->create(),
            ['fee_amount' => '8500.00'],
        );

        if ($departure->fresh()->requiresGuideService()) {
            app(AssignTourGuide::class)->handle(
                $departure->fresh(),
                $this->journeyAdmin(),
                TourGuide::factory()->create(),
                ['fee_amount' => '2400.00'],
            );
        }

        return $departure->fresh();
    }
}
