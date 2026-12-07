<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\JourneyBookingResource\Pages\ViewJourneyBooking;
use App\Models\JourneyBooking;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * Confirming a booking, and reading the money on the list.
 *
 * Two audit findings meet here. The confirmation modal's entire description
 * was "Not paid yet" — a guide-payment label — and it never showed the price
 * being agreed to. And the list's status column and status filter were both
 * headed "Pending", so a column of statuses looked like a column about
 * pending bookings, while what a customer had paid and still owed could not
 * be read from the list at all.
 *
 * The invariants under test are the ones that could cost money: the modal
 * must state the real agreed figure rather than a flattering zero, the
 * list's figures must be the derived ones rather than new stored numbers,
 * and every one of them must stay behind the financial permission.
 */
class AdminBookingConfirmationAndListTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPermissions();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * The confirmation modal's rendered description.
     *
     * Read from the mounted action rather than from the page's HTML: a
     * modal body is not in the page markup until the browser opens it, so a
     * assertSee() against the page would pass on text that happens to
     * appear elsewhere on the record — which is exactly how an earlier
     * version of these tests fooled itself.
     */
    private function confirmationDescription(JourneyBooking $booking): string
    {
        $component = Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getRouteKey()])
            ->mountAction(TestAction::make('confirmJourneyBooking'));

        return (string) $component->instance()->getMountedAction()?->getModalDescription();
    }

    // ── The confirmation modal (F9) ──────────────────────────────────────

    /** The agreement, in the words it would be read out in. */
    public function test_the_confirmation_states_the_agreement_and_its_figures(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');

        $booking = JourneyBooking::factory()->readyToConfirm()->create([
            'customer_full_name' => 'Omar Said',
            'adults_count' => 2,
            'children_count' => 0,
            'original_price_amount' => '406.00',
        ]);

        $description = $this->confirmationDescription($booking);

        $this->assertStringContainsString(__('admin.journey_bookings.confirm_records_agreement'), $description);
        $this->assertStringContainsString('Omar Said', $description);
        $this->assertStringContainsString('406.00', $description);
        $this->assertStringContainsString(__('admin.journey_bookings.confirm_outstanding'), $description);
        // What confirming does NOT do — the three assignments people assume
        // this button performs, and the payment it does not take.
        $this->assertStringContainsString(__('admin.journey_bookings.confirm_does_not'), $description);
    }

    /**
     * The travel date is written in the language the panel is set to.
     *
     * It came from toFormattedDateString(), which is English whatever the
     * locale is, so an Arabic modal read "Jan 20, 2027" among its Arabic
     * labels.
     */
    public function test_the_confirmation_travel_date_follows_the_panel_language(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $booking = JourneyBooking::factory()->readyToConfirm()->create([
            'travel_date' => '2027-01-20',
        ]);

        app()->setLocale('ar');

        $this->assertStringContainsString(
            Carbon::parse('2027-01-20')->locale('ar')->translatedFormat('M j, Y'),
            $this->confirmationDescription($booking),
        );
    }

    /** The borrowed guide-payment fragment is gone. */
    public function test_the_confirmation_no_longer_describes_itself_as_not_paid_yet(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $booking = JourneyBooking::factory()->readyToConfirm()->create();

        $this->assertStringNotContainsString(
            __('admin.journey_bookings.tour_guide_unpaid'),
            $this->confirmationDescription($booking),
        );
    }

    /** Money already taken is shown, so the agreement is read in context. */
    public function test_the_confirmation_shows_what_has_already_been_collected(): void
    {
        $admin = $this->journeyAdmin();
        $this->actingAs($admin, 'admin');

        $booking = JourneyBooking::factory()->readyToConfirm()->create([
            'original_price_amount' => '400.00',
        ]);

        app(RecordJourneyCustomerCollection::class)->handle(
            $booking->fresh(),
            $admin,
            ['amount' => '150.00', 'received_by' => CollectionRecipient::Company->value],
        );

        $description = $this->confirmationDescription($booking->fresh());

        $this->assertStringContainsString('150.00', $description);
        $this->assertStringContainsString('250.00', $description);
    }

    /** A booking priced on request says so instead of showing nothing owed. */
    public function test_a_booking_with_no_price_says_the_price_is_not_agreed(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');

        $booking = JourneyBooking::factory()->readyToConfirm()->create([
            'original_price_amount' => null,
            'final_price_amount' => null,
        ]);

        $this->assertStringContainsString(
            __('admin.journey_bookings.confirm_price_not_agreed'),
            $this->confirmationDescription($booking),
        );
    }

    /** The figures stay behind the financial permission. */
    public function test_an_administrator_without_the_financial_permission_sees_the_agreement_without_the_money(): void
    {
        $operator = $this->adminWith(
            'journey_bookings.view',
            'journey_bookings.confirm',
        );
        $this->actingAs($operator, 'admin');

        $booking = JourneyBooking::factory()->readyToConfirm()->create([
            'original_price_amount' => '406.00',
        ]);

        $description = $this->confirmationDescription($booking);

        $this->assertStringContainsString(__('admin.journey_bookings.confirm_records_agreement'), $description);
        $this->assertStringNotContainsString('406.00', $description);
        $this->assertStringNotContainsString(__('admin.journey_bookings.confirm_agreed_price'), $description);
    }

    /** Confirming still works, and still runs the domain action. */
    public function test_the_rewritten_modal_still_confirms_through_the_action(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $booking = JourneyBooking::factory()->readyToConfirm()->onCrewedDeparture()->create();

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getRouteKey()])
            ->callAction(TestAction::make('confirmJourneyBooking'));

        $this->assertSame(JourneyBookingStatus::Confirmed, $booking->fresh()->status);
    }

    /**
     * Confirmation needs no operational preparation — the business confirms
     * long before a van is arranged, and that must stay possible.
     */
    public function test_a_booking_with_no_departure_driver_or_guide_can_still_be_confirmed(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        $booking = JourneyBooking::factory()->readyToConfirm()->create([
            'journey_departure_id' => null,
        ]);

        Livewire::test(ViewJourneyBooking::class, ['record' => $booking->getRouteKey()])
            ->callAction(TestAction::make('confirmJourneyBooking'));

        $fresh = $booking->fresh();

        $this->assertSame(JourneyBookingStatus::Confirmed, $fresh->status);
        $this->assertNull($fresh->journey_departure_id);
        $this->assertSame('0.00', $fresh->collectedAmount(), 'Confirming records no payment.');
    }

    // ── The list (F10 and P2.4) ──────────────────────────────────────────

    /** The status column is headed "Status", not "Pending". */
    public function test_the_status_column_and_filter_are_not_labelled_pending(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');
        JourneyBooking::factory()->create();

        $component = Livewire::test(ListJourneyBookings::class);

        $component->assertTableColumnExists('status');

        $this->assertSame(
            __('admin.journey_bookings.booking_status'),
            $component->instance()->getTable()->getColumn('status')->getLabel(),
        );

        $this->assertSame(
            __('admin.journey_bookings.booking_status'),
            $component->instance()->getTable()->getFilter('status')->getLabel(),
        );
    }

    /** Collected and outstanding are readable from the list itself. */
    public function test_the_list_shows_the_agreed_collected_and_outstanding_amounts(): void
    {
        $admin = $this->journeyAdmin();
        $this->actingAs($admin, 'admin');

        $booking = JourneyBooking::factory()->confirmed()->create([
            'original_price_amount' => '400.00',
            'final_price_amount' => '400.00',
        ]);

        app(RecordJourneyCustomerCollection::class)->handle(
            $booking->fresh(),
            $admin,
            ['amount' => '150.00', 'received_by' => CollectionRecipient::Company->value],
        );

        Livewire::test(ListJourneyBookings::class)
            ->assertTableColumnExists('collected')
            ->assertTableColumnExists('outstanding')
            ->assertTableColumnExists('collection_status')
            ->assertSee('400.00')
            ->assertSee('150.00')
            ->assertSee('250.00')
            ->assertSee(__('admin.journey_collections.status_partially_paid'));
    }

    /** All three stay behind the financial permission. */
    public function test_the_financial_columns_are_hidden_without_the_permission(): void
    {
        $operator = $this->adminWith('journey_bookings.view');
        $this->actingAs($operator, 'admin');

        JourneyBooking::factory()->confirmed()->create([
            'original_price_amount' => '400.00',
            'final_price_amount' => '400.00',
        ]);

        $component = Livewire::test(ListJourneyBookings::class);

        foreach (['final_price_amount', 'collected', 'outstanding', 'collection_status'] as $column) {
            $this->assertFalse(
                $component->instance()->getTable()->getColumn($column)->isVisible(),
                "The $column column must not render for an administrator without journey_bookings.view_financials.",
            );
        }
    }

    /**
     * No extra query per row. The collections are eager-loaded for the whole
     * page, so three financial columns over twenty bookings must not become
     * sixty reads.
     */
    public function test_the_financial_columns_add_no_query_per_row(): void
    {
        $admin = $this->journeyAdmin();
        $this->actingAs($admin, 'admin');

        JourneyBooking::factory()->count(20)->confirmed()->create([
            'original_price_amount' => '400.00',
            'final_price_amount' => '400.00',
        ]);

        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });

        Livewire::test(ListJourneyBookings::class)->assertOk();

        $this->assertLessThan(
            40,
            $queries,
            "Rendering 20 bookings took $queries queries, which suggests a read per row.",
        );
    }

    /** A booking with no price shows a dash, never a zero. */
    public function test_a_booking_priced_on_request_shows_no_amount_rather_than_zero(): void
    {
        $this->actingAs($this->journeyAdmin(), 'admin');

        JourneyBooking::factory()->create([
            'original_price_amount' => null,
            'final_price_amount' => null,
            'customer_full_name' => 'Unpriced Party',
        ]);

        $component = Livewire::test(ListJourneyBookings::class)->assertSee('Unpriced Party');

        $this->assertNull(
            $component->instance()->getTable()->getColumn('outstanding')
                ->record(JourneyBooking::query()->latest('id')->firstOrFail())->getState(),
            'An unknown balance is not nothing owed.',
        );
    }
}
