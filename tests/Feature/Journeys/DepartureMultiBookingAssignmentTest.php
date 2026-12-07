<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\AssignBookingsToDeparture;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Putting several bookings on one departure in one administrative act.
 *
 * The audit measured the old workflow: merging *n* parties was *n*
 * open-select-submit cycles, and the planner had to know the references
 * because nothing listed the bookings that had no departure. Worse, a set
 * that did not fit could be discovered half-applied — the first three
 * saved, the fourth refused, and nothing afterwards saying so except a head
 * count that looked wrong.
 *
 * The invariants under test are the ones that could cost money or break an
 * agreement: the whole selected set is validated and applied as one
 * transaction or not at all, capacity is still counted from locked rows, a
 * vehicle sold as exclusive is still not shared without somebody recording
 * why, and no customer's price, type or snapshot is touched by any of it.
 */
class DepartureMultiBookingAssignmentTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->date = now()->addDays(14)->toDateString();
    }

    private function departure(?Journey $journey = null): JourneyDeparture
    {
        return JourneyDeparture::factory()
            ->for($journey ?? $this->publishedJourney())
            ->on($this->date)
            ->create();
    }

    private function booking(
        Journey $journey,
        int $adults = 4,
        JourneyBookingType $type = JourneyBookingType::Group,
        string $price = '600.00',
    ): JourneyBooking {
        return JourneyBooking::factory()->for($journey)->travellingOn($this->date)->create([
            'booking_type' => $type,
            'adults_count' => $adults,
            'children_count' => 0,
            'original_price_amount' => $price,
            'status' => JourneyBookingStatus::Confirmed,
        ]);
    }

    /** @param  array<int, int>  $ids */
    private function assign(JourneyDeparture $departure, array $ids, array $sharing = []): void
    {
        app(AssignBookingsToDeparture::class)->handle(
            $this->journeyAdmin(),
            $departure,
            $ids,
            $sharing,
        );
    }

    // ── One operation, several bookings ──────────────────────────────────

    /** Two parties of four become one microbus in one act. */
    public function test_two_compatible_bookings_are_assigned_in_one_operation(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $first = $this->booking($journey);
        $second = $this->booking($journey);

        $this->assign($departure, [$first->getKey(), $second->getKey()]);

        $this->assertSame($departure->getKey(), $first->fresh()->journey_departure_id);
        $this->assertSame($departure->getKey(), $second->fresh()->journey_departure_id);
        $this->assertSame(8, $departure->fresh()->passengerCount());
        $this->assertSame(VehicleCategory::Microbus, $departure->fresh()->operationalVehicle());
    }

    /**
     * The decision is in the trail as a decision, beside the per-booking
     * entries. Which parties travel together is the thing that was decided.
     */
    public function test_the_set_is_recorded_in_the_audit_trail(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $first = $this->booking($journey);
        $second = $this->booking($journey);

        $this->assign($departure, [$first->getKey(), $second->getKey()]);

        $activity = $departure->activities()
            ->where('description', 'journey_departure.bookings_assigned')
            ->sole();

        $this->assertSame(2, $activity->properties['bookings_assigned']);
        $this->assertSame(8, $activity->properties['travellers_added']);
        $this->assertEqualsCanonicalizing(
            [$first->reference, $second->reference],
            $activity->properties['booking_references'],
        );
    }

    /** A single booking still works, and writes no set-level entry. */
    public function test_one_booking_is_assigned_without_a_set_entry(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $booking = $this->booking($journey);

        $this->assign($departure, [$booking->getKey()]);

        $this->assertSame($departure->getKey(), $booking->fresh()->journey_departure_id);
        $this->assertSame(
            0,
            $departure->activities()->where('description', 'journey_departure.bookings_assigned')->count(),
        );
    }

    /**
     * A private booking on a departure of its own — the commonest operation
     * there is, and one the old Group-only selector made impossible.
     */
    public function test_a_private_booking_gets_a_departure_of_its_own(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $booking = $this->booking($journey, adults: 2, type: JourneyBookingType::Private, price: '406.00');

        $this->assign($departure, [$booking->getKey()]);

        $fresh = $booking->fresh();

        $this->assertSame($departure->getKey(), $fresh->journey_departure_id);
        // Nothing was shared, so nothing had to be authorized.
        $this->assertNull($fresh->shared_departure_authorized_at);
        $this->assertSame(VehicleCategory::PrivateCar, $departure->fresh()->operationalVehicle());
    }

    // ── All or nothing ──────────────────────────────────────────────────

    /**
     * THE rule of this section. One impossible choice in the set applies
     * none of it — not the two that would have fitted.
     */
    public function test_an_invalid_set_assigns_nothing_at_all(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $good = $this->booking($journey);
        $alsoGood = $this->booking($journey);
        // Already somewhere else, which the action refuses.
        $taken = $this->booking($journey);
        $taken->forceFill(['journey_departure_id' => $this->departure($journey)->getKey()])->save();

        try {
            $this->assign($departure, [$good->getKey(), $alsoGood->getKey(), $taken->getKey()]);
            $this->fail('A set containing an already assigned booking must be refused.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertNull($good->fresh()->journey_departure_id, 'Nothing in a refused set is applied.');
        $this->assertNull($alsoGood->fresh()->journey_departure_id);
        $this->assertSame(0, $departure->fresh()->bookings()->count());
    }

    /**
     * Capacity is checked across the whole set, not booking by booking
     * against the departure as it stands.
     */
    public function test_a_set_that_outgrows_the_largest_vehicle_is_refused_entirely(): void
    {
        $journey = $this->journeyWithMinibus();
        $departure = $this->departure($journey);
        $bookings = [
            $this->booking($journey, adults: 8)->getKey(),
            $this->booking($journey, adults: 8)->getKey(),
            $this->booking($journey, adults: 8)->getKey(),
        ];

        try {
            $this->assign($departure, $bookings);
            $this->fail('Twenty-four travellers do not fit the largest vehicle the operation runs.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertSame(0, $departure->fresh()->bookings()->count());
        $this->assertSame(0, $departure->fresh()->passengerCount());
    }

    /** Sixteen in a minibus is the limit, and it is allowed. */
    public function test_a_set_that_exactly_fills_the_minibus_is_allowed(): void
    {
        $journey = $this->journeyWithMinibus();
        $departure = $this->departure($journey);

        $this->assign($departure, [
            $this->booking($journey, adults: 8)->getKey(),
            $this->booking($journey, adults: 8)->getKey(),
        ]);

        $this->assertSame(16, $departure->fresh()->passengerCount());
        $this->assertSame(VehicleCategory::Minibus, $departure->fresh()->operationalVehicle());
    }

    /** An empty selection is refused rather than silently doing nothing. */
    public function test_an_empty_selection_is_refused(): void
    {
        $this->expectException(JourneyDepartureException::class);

        $this->assign($this->departure(), []);
    }

    /** A booking that vanished between listing and submitting is refused. */
    public function test_a_selection_naming_a_missing_booking_assigns_nothing(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $booking = $this->booking($journey);

        try {
            $this->assign($departure, [$booking->getKey(), 999_999]);
            $this->fail('A selection naming a booking that does not exist must be refused.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertNull($booking->fresh()->journey_departure_id);
    }

    // ── Exclusivity, in both directions ─────────────────────────────────

    /** A private customer's van is not shared without a recorded reason. */
    public function test_sharing_a_private_booking_without_authorization_is_refused(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $group = $this->booking($journey);
        $private = $this->booking($journey, adults: 2, type: JourneyBookingType::Private);

        try {
            $this->assign($departure, [$group->getKey(), $private->getKey()]);
            $this->fail('A private booking may not share a vehicle without a recorded authorization.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertNull($group->fresh()->journey_departure_id);
        $this->assertNull($private->fresh()->journey_departure_id);
    }

    /** With the reason recorded, it is allowed — and the reason is kept. */
    public function test_an_authorized_private_sharing_records_who_allowed_it_and_why(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $group = $this->booking($journey);
        $private = $this->booking($journey, adults: 2, type: JourneyBookingType::Private);
        $admin = $this->journeyAdmin();

        app(AssignBookingsToDeparture::class)->handle(
            $admin,
            $departure,
            [$group->getKey(), $private->getKey()],
            ['authorization_note' => 'Customer agreed by telephone to share with the Said party.'],
        );

        $fresh = $private->fresh();

        $this->assertSame($departure->getKey(), $fresh->journey_departure_id);
        $this->assertNotNull($fresh->shared_departure_authorized_at);
        $this->assertSame($admin->getKey(), $fresh->shared_departure_authorized_by_admin_id);
        $this->assertStringContainsString('telephone', (string) $fresh->shared_departure_authorization_note);
        // And the agreement itself is untouched: still a private booking,
        // still at its own price.
        $this->assertSame(JourneyBookingType::Private, $fresh->booking_type);
    }

    // ── What assignment does not touch ──────────────────────────────────

    /**
     * The customers' financial records are not operational material. Merging
     * is a decision about which van leaves at seven in the morning.
     */
    public function test_assigning_a_set_leaves_every_customer_agreement_alone(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $first = $this->booking($journey, price: '600.00');
        $second = $this->booking($journey, price: '480.00');

        $before = [
            $first->getKey() => $first->only(['booking_type', 'original_price_amount', 'final_price_amount', 'original_price_breakdown', 'status']),
            $second->getKey() => $second->only(['booking_type', 'original_price_amount', 'final_price_amount', 'original_price_breakdown', 'status']),
        ];

        $this->assign($departure, [$first->getKey(), $second->getKey()]);

        foreach ($before as $id => $snapshot) {
            $after = JourneyBooking::query()->findOrFail($id);

            foreach ($snapshot as $column => $value) {
                $this->assertEquals($value, $after->{$column}, "Assignment must not change $column.");
            }
        }
    }

    // ── Through the panel ───────────────────────────────────────────────

    /**
     * The selector offers the bookings an operator could not find before,
     * with what each one would bring.
     */
    public function test_the_selector_lists_eligible_bookings_with_their_parties(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $group = $this->booking($journey);
        $private = $this->booking($journey, adults: 2, type: JourneyBookingType::Private);
        // Not eligible: a different date.
        $elsewhere = JourneyBooking::factory()->for($journey)
            ->travellingOn(now()->addDays(20)->toDateString())
            ->create(['booking_type' => JourneyBookingType::Group, 'adults_count' => 4]);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('assignBookingsToDeparture')
            ->assertMountedActionModalSee($group->reference)
            // Private bookings are offered too: one needs a departure of its
            // own, and a Group-only list left no way to give it one.
            ->assertMountedActionModalSee($private->reference)
            ->assertMountedActionModalSee(__('admin.journey_departures.travellers_count', ['count' => 4]))
            ->assertMountedActionModalDontSee($elsewhere->reference);
    }

    /** The projection prices the whole selection, not one booking of it. */
    public function test_the_projection_describes_the_combined_party(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $first = $this->booking($journey);
        $second = $this->booking($journey);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('assignBookingsToDeparture')
            ->setActionData(['booking_ids' => [$first->getKey(), $second->getKey()]])
            ->assertMountedActionModalSee(__('admin.journey_departures.selection_party', [
                'bookings' => 2,
                'travellers' => 8,
                'from' => 0,
                'to' => 8,
            ]))
            ->assertMountedActionModalSee(VehicleCategory::Microbus->label());
    }

    /**
     * One private party travelling alone keeps the vehicle it bought.
     *
     * The projection has to answer with the vehicle the departure will
     * actually need, not with the smallest shared van: a sentence that says
     * microbus before a record that says private car teaches an operator to
     * distrust the projection.
     */
    public function test_the_projection_names_the_private_vehicle_for_a_party_travelling_alone(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $private = $this->booking($journey, 2, JourneyBookingType::Private, '406.00');

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('assignBookingsToDeparture')
            ->setActionData(['booking_ids' => [$private->getKey()]])
            ->assertMountedActionModalSee(VehicleCategory::PrivateCar->label())
            ->assertMountedActionModalDontSee(VehicleCategory::Microbus->label());

        $this->assign($departure, [$private->getKey()]);

        $this->assertSame(VehicleCategory::PrivateCar, $departure->fresh()->operationalVehicle());
    }

    /**
     * On an empty departure the projection states the figure and stops.
     *
     * There is no profit "as the departure stands" when nobody is on board,
     * and the sentence that said so blamed a missing operating cost — a
     * configuration problem the journey did not have.
     */
    public function test_the_first_assignment_is_not_explained_as_a_missing_cost(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $booking = $this->booking($journey);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('assignBookingsToDeparture')
            ->setActionData(['booking_ids' => [$booking->getKey()]])
            ->assertMountedActionModalDontSee(__('admin.journey_departures.cost_not_estimable_reason'));
    }

    /**
     * The confirmation names what went on the van.
     *
     * One sentence written for one booking ("Booking assigned to the
     * departure") is not a report of a set: it leaves the administrator to
     * go and check which of the three they ticked actually landed.
     */
    public function test_the_confirmation_names_every_booking_it_assigned(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $first = $this->booking($journey);
        $second = $this->booking($journey);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->callAction('assignBookingsToDeparture', ['booking_ids' => [$first->getKey(), $second->getKey()]])
            ->assertHasNoActionErrors()
            ->assertNotified(__('admin.journey_departures.assigned_set', [
                'count' => 2,
                'travellers' => 8,
                'references' => $first->reference.', '.$second->reference,
            ]));
    }

    /** Both bookings land through the panel in one submit. */
    public function test_the_panel_assigns_both_bookings_in_one_submit(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);
        $first = $this->booking($journey);
        $second = $this->booking($journey);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->callAction('assignBookingsToDeparture', ['booking_ids' => [$first->getKey(), $second->getKey()]])
            ->assertHasNoActionErrors();

        $this->assertSame(8, $departure->fresh()->passengerCount());
    }

    /**
     * No query per booking. The selector and its projection read one page of
     * eligible bookings, not one page per tick.
     */
    public function test_mounting_the_selector_does_not_query_per_eligible_booking(): void
    {
        $journey = $this->publishedJourney();
        $departure = $this->departure($journey);

        foreach (range(1, 8) as $ignored) {
            $this->booking($journey);
        }

        $this->actingAs($this->journeyAdmin(), 'admin');

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('assignBookingsToDeparture');

        $this->assertLessThan(
            60,
            $queries,
            "Mounting the selector over eight eligible bookings took $queries queries, which suggests a read per booking.",
        );
    }
}
