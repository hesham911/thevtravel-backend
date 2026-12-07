<?php

namespace Tests\Feature\Journeys;

use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Filament\Resources\JourneyDepartureResource\RelationManagers\BookingsRelationManager;
use App\Models\Admin;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Support\Journeys\JourneyLabel;
use App\Support\Pricing\Egp;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The departure page as one workspace: what it shows, to whom, and at what
 * cost to the database.
 *
 * The behaviour under test is not the layout — a section's heading can move
 * without anybody being misinformed. It is the three properties a workspace
 * that gathers several records in one place can quietly break:
 *
 *   - it names records the way an operator knows them, not the way the
 *     database stores them;
 *   - every section still answers to its own permission, so gathering the
 *     operation in one page did not turn one broad permission into all of
 *     them;
 *   - and assembling it reads the database a bounded number of times,
 *     whatever is on the departure.
 */
class DepartureWorkspaceTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->date = now()->addDays(10)->toDateString();
        JourneyDepartureWorkspace::flush();
    }

    /**
     * A crewed departure carrying one party, with one expense answered and
     * one still open — enough for every section to have something to say.
     *
     * @return array{JourneyDeparture, Journey}
     */
    private function operation(int $parties = 1): array
    {
        $journey = $this->publishedJourney();

        $departure = JourneyDeparture::factory()
            ->for($journey)
            ->on($this->date)
            ->crewed('8500.00', '1200.00')
            ->create();

        for ($i = 0; $i < $parties; $i++) {
            JourneyBooking::factory()->for($journey)->travellingOn($this->date)->create([
                'journey_departure_id' => $departure->getKey(),
                'booking_type' => JourneyBookingType::Group,
                'adults_count' => 2,
                'children_count' => 0,
                'original_price_amount' => '600.00',
                'status' => JourneyBookingStatus::Confirmed,
            ]);
        }

        return [$departure->fresh(), $journey];
    }

    // ── It names things the way an operator knows them ───────────────────

    /**
     * The journey is shown by its title. The slug is a URL, not a name, and
     * a page that leads with one asks an operator to recognize the record by
     * its database identity.
     */
    public function test_the_journey_is_named_by_its_title_and_not_its_slug(): void
    {
        [$departure, $journey] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertSuccessful()
            ->assertSee(JourneyLabel::for($journey));

        $this->assertNotSame($journey->slug, JourneyLabel::for($journey));
    }

    /** Every section of the workspace is on the page, in one place. */
    public function test_the_workspace_gathers_the_whole_operation_on_one_page(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertSuccessful()
            ->assertSee(__('admin.journey_departures.section_departure'))
            ->assertSee(__('admin.journey_departures.section_crew'))
            ->assertSee(__('admin.journey_departures.reconciliation_heading'))
            ->assertSee(__('admin.journey_departures.section_economics'))
            ->assertSee(__('admin.journey_departures.operational_obligations'));
    }

    /**
     * An expense is listed by the name the journey gives it, never by the
     * opaque key the association is made with.
     */
    public function test_an_expense_is_listed_by_its_name_and_not_its_key(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertSuccessful()
            ->assertSee('Attraction permits')
            ->assertDontSee('item_permits');
    }

    // ── Each section answers to its own permission ───────────────────────

    /**
     * A dispatcher may run the operation and may not read its money. The
     * financial sections are absent rather than empty, and the figures are
     * nowhere on the page.
     */
    public function test_an_operator_without_the_financial_permission_sees_no_money(): void
    {
        [$departure] = $this->operation();

        $this->actingAs($this->dispatcher(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertSuccessful()
            ->assertSee(__('admin.journey_departures.section_departure'))
            ->assertDontSee(__('admin.journey_departures.section_economics'))
            ->assertDontSee(__('admin.journey_departures.operational_obligations'))
            ->assertDontSee(__('admin.journey_departures.reconciliation_heading'))
            ->assertDontSee('8,500.00');
    }

    /** And the same operator sees no money in the bookings table either. */
    public function test_the_bookings_table_hides_the_figures_from_the_same_operator(): void
    {
        [$departure] = $this->operation();

        $this->actingAs($this->dispatcher(), 'admin');

        Livewire::test(BookingsRelationManager::class, [
            'ownerRecord' => $departure,
            'pageClass' => ViewJourneyDeparture::class,
        ])
            ->assertSuccessful()
            ->assertDontSee(__('admin.journey_bookings.collected_amount'))
            ->assertDontSee(__('admin.journey_bookings.outstanding_amount'));
    }

    /**
     * Gathering the operation in one page did not make one permission grant
     * the others: the operator who may only read financials gets the
     * figures and none of the three operational actions.
     */
    public function test_reading_the_financials_authorizes_no_action(): void
    {
        [$departure] = $this->operation();

        $this->actingAs($this->adminWith(
            'journey_departures.view',
            'journey_bookings.view',
            'journey_bookings.view_financials',
        ), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertSuccessful()
            ->assertSee(__('admin.journey_departures.section_economics'))
            ->assertActionHidden('assignBookingsToDeparture')
            ->assertActionHidden('recordDepartureCosts')
            ->assertActionHidden('payTransportationFee')
            ->assertActionHidden('payTourGuide');
    }

    /**
     * The realised cost on the page is the whole cost.
     *
     * The EGP figure read the expense rows alone while the dollar figure
     * beside it included the two agreed fees, so the same operation had two
     * costs on one screen and the smaller one was labelled "Actual cost".
     */
    public function test_the_realised_cost_includes_the_agreed_fees(): void
    {
        [$departure] = $this->operation();

        foreach ([['item_permits', 'Attraction permits', '5200.00'], ['item_meals', 'Lunch', '950.00']] as [$key, $label, $amount]) {
            JourneyDepartureExpense::factory()->create([
                'journey_departure_id' => $departure->getKey(),
                'item_key' => $key,
                'label' => $label,
                'status' => ActualExpenseStatus::Incurred,
                'amount_egp' => $amount,
                'incurred_on' => $this->date,
            ]);
        }

        $this->actingAs($this->journeyAdmin(), 'admin');
        JourneyDepartureWorkspace::flush();

        // 8 500 + 1 200 + 5 200 + 950.
        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertSuccessful()
            ->assertSee(Egp::formatWithCurrency('15850.00'))
            ->assertDontSee(Egp::formatWithCurrency('6150.00'));
    }

    // ── Settling a provider after the operation closed ───────────────────

    /**
     * A completed departure is still settled: drivers and guides are
     * commonly paid days later, and the financial actions stay available
     * once the operational ones are gone.
     */
    public function test_the_provider_settlements_outlive_the_completion(): void
    {
        $journey = $this->publishedJourney();

        $departure = JourneyDeparture::factory()
            ->for($journey)
            ->on(now()->subDay()->toDateString())
            ->crewed('8500.00', '1200.00')
            ->completed()
            ->create();

        JourneyBooking::factory()->for($journey)->travellingOn(now()->subDay()->toDateString())->create([
            'journey_departure_id' => $departure->getKey(),
            'booking_type' => JourneyBookingType::Group,
            'adults_count' => 2,
            'original_price_amount' => '600.00',
            'status' => JourneyBookingStatus::Completed,
        ]);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->fresh()->getKey()])
            ->assertSuccessful()
            ->assertActionVisible('payTransportationFee')
            ->assertActionVisible('recordDepartureCosts')
            ->assertActionHidden('assignBookingsToDeparture');
    }

    // ── Assembling it is bounded ─────────────────────────────────────────

    /**
     * The page assembles the same economics for a dozen entries. Reading
     * them from one memoised assembly rather than recomputing per entry is
     * the difference between a page that grows with the operation and one
     * that does not: eight parties and both expense rows answered must cost
     * no more reads than one party does, give or take the rows themselves.
     */
    public function test_the_workspace_reads_the_database_a_bounded_number_of_times(): void
    {
        [$small] = $this->operation(1);
        $admin = $this->journeyAdmin();
        $this->actingAs($admin, 'admin');

        $one = $this->queriesToRender($small);

        [$large] = $this->operation(8);

        foreach (['item_permits' => '9000.00', 'item_meals' => '1800.00'] as $key => $amount) {
            JourneyDepartureExpense::factory()->create([
                'journey_departure_id' => $large->getKey(),
                'item_key' => $key,
                'label' => $key === 'item_permits' ? 'Attraction permits' : 'Lunch',
                'status' => ActualExpenseStatus::Incurred,
                'amount_egp' => $amount,
                'incurred_on' => $this->date,
            ]);
        }

        $eight = $this->queriesToRender($large->fresh());

        $this->assertLessThanOrEqual(
            $one + 6,
            $eight,
            "Rendering eight parties took {$eight} queries against {$one} for one: the assembly grows with the operation.",
        );
    }

    private function queriesToRender(JourneyDeparture $departure): int
    {
        JourneyDepartureWorkspace::flush();
        DB::flushQueryLog();
        DB::enableQueryLog();

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])->assertSuccessful();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        DB::flushQueryLog();

        return $count;
    }

    /** An operator who runs departures and may not read their money. */
    private function dispatcher(): Admin
    {
        return $this->adminWith(
            'journey_departures.view',
            'journey_departures.update',
            'journey_departures.assign',
            'journey_bookings.view',
        );
    }
}
