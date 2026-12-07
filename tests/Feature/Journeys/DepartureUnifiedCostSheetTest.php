<?php

namespace Tests\Feature\Journeys;

use App\Actions\Journeys\SaveDepartureOperationalCosts;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Support\Pricing\Egp;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * One form for everything a departure cost.
 *
 * The audit's W4 was "blocked, 0 steps possible"; Batch 1 unblocked it and
 * left a workflow that was one modal per expense — open, pick the item from
 * a select, type a figure, submit, repeat. The owner rejected that outright,
 * and rightly: a cost sheet you cannot see while you fill it in does not get
 * filled in.
 *
 * What is under test here is that making it one form changed nothing about
 * the financial architecture. Each amount still has exactly one
 * authoritative record — the combined transportation fee and the guide's fee
 * on the departure, every other expense as its own row — each is still
 * written by the domain action that owns it behind that action's own
 * permission, and an unanswered line is still unanswered rather than a zero
 * nobody typed.
 */
class DepartureUnifiedCostSheetTest extends TestCase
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
     * A real operation: one party of four on a crewed departure, so the two
     * agreed fees are in place and the expense rows are the question.
     *
     * @return array{JourneyDeparture, Journey}
     */
    private function operation(?Journey $journey = null, bool $crewed = true): array
    {
        $journey ??= $this->publishedJourney();

        $factory = JourneyDeparture::factory()->for($journey)->on($this->date);

        if ($crewed) {
            $factory = $factory->crewed('8500.00', '1200.00');
        }

        $departure = $factory->create();

        JourneyBooking::factory()->for($journey)->travellingOn($this->date)->create([
            'journey_departure_id' => $departure->getKey(),
            'booking_type' => JourneyBookingType::Group,
            'adults_count' => 4,
            'children_count' => 0,
            'original_price_amount' => '600.00',
            'status' => JourneyBookingStatus::Confirmed,
        ]);

        return [$departure->fresh(), $journey];
    }

    /** @param  array<string, mixed>  $data */
    private function save(JourneyDeparture $departure, array $data, ?Admin $admin = null): array
    {
        JourneyDepartureWorkspace::flush();

        return app(SaveDepartureOperationalCosts::class)->handle(
            $departure->fresh(),
            $admin ?? $this->journeyAdmin(),
            $data,
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function linesByKey(JourneyDeparture $departure): array
    {
        JourneyDepartureWorkspace::flush();
        $lines = [];

        foreach (app(JourneyDepartureReconciliation::class)->lines($departure->fresh()) as $line) {
            $lines[$line['key']] = $line;
        }

        return $lines;
    }

    /**
     * The realised cost of the whole operation: the two agreed fees plus the
     * recorded expenses, null while any applicable line is still unanswered.
     *
     * The departure's own row-level sum cannot know which budgeted lines
     * nobody has answered yet, so it is the wrong figure to assert a total
     * against.
     */
    private function actualCost(JourneyDeparture $departure): ?string
    {
        JourneyDepartureWorkspace::flush();

        return app(JourneyDepartureCosting::class)->for($departure->fresh())->actualCostEgp();
    }

    // ── The sheet presents the applicable expenses ──────────────────────

    /**
     * Nobody retypes the budget. Every expense this departure incurs is
     * already on the form, with what it was budgeted at.
     */
    public function test_the_sheet_presents_every_applicable_expense_with_its_budget(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalSee('Attraction permits')
            ->assertMountedActionModalSee('Lunch')
            // 2 500 per traveller over four travellers.
            // The budget, formatted as money rather than as a column value.
            ->assertMountedActionModalSee(Egp::formatWithCurrency('10000.00'))
            ->assertMountedActionModalSee(__('admin.journey_departures.cost_sheet_unanswered'));
    }

    /**
     * The guide's fee is NOT one of those rows. It is the agreed obligation,
     * entered with the guide's assignment, and a second place to enter it is
     * how the same money gets subtracted twice.
     */
    public function test_the_guide_fee_is_not_an_expense_row_on_the_sheet(): void
    {
        [$departure] = $this->operation();

        $keys = array_column(app(JourneyDepartureWorkspace::class)->costSheetRows($departure), 'key');

        $this->assertContains('item_permits', $keys);
        $this->assertNotContains('item_guide', $keys, 'The guide fee is an agreement, not an expense row.');
        $this->assertNotContains(JourneyDepartureReconciliation::TRANSPORTATION, $keys);
    }

    /** And recording it as an expense anyway is refused. */
    public function test_recording_the_guide_fee_as_an_expense_is_refused(): void
    {
        [$departure] = $this->operation();

        $this->expectException(JourneyDepartureException::class);

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_guide', 'label' => 'Tour guide', 'status' => 'incurred', 'amount_egp' => '1200.00'],
            ],
        ]);
    }

    // ── Several amounts, one submission ─────────────────────────────────

    /** THE point of the batch: two expenses, one save, no modal per line. */
    public function test_several_expenses_are_recorded_in_one_submission(): void
    {
        [$departure] = $this->operation();

        $result = $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
                ['key' => 'item_meals', 'label' => 'Lunch', 'status' => 'incurred', 'amount_egp' => '1800.00'],
            ],
        ]);

        $this->assertSame(2, $result['expenses']);
        $this->assertSame(2, $departure->fresh()->expenses()->count());

        $lines = $this->linesByKey($departure);
        $this->assertSame('9000.00', $lines['item_permits']['actual_egp']);
        $this->assertSame('1800.00', $lines['item_meals']['actual_egp']);
        // Both answered, so the realised cost is a figure rather than
        // unknown: 8 500 transport + 1 200 guide + 9 000 + 1 800.
        $this->assertSame('20500.00', $this->actualCost($departure));
    }

    /** Through the panel, in one submit. */
    public function test_the_panel_saves_several_expenses_in_one_submit(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->callAction('recordDepartureCosts', [
                'egp_per_usd' => '50.0000',
                // The sheet's own rows, in the sheet's own order — the form
                // offers one row per applicable expense and the submission
                // answers them where they stand.
                'expenses' => [
                    ['status' => ActualExpenseStatus::Incurred->value, 'amount_egp' => '9000.00'],
                    ['status' => ActualExpenseStatus::Incurred->value, 'amount_egp' => '1800.00'],
                ],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified();

        $this->assertSame(2, $departure->fresh()->expenses()->count());
    }

    /** The confirmation says what was saved and what was left open. */
    public function test_the_confirmation_counts_what_was_saved_and_what_was_not(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->callAction('recordDepartureCosts', [
                'egp_per_usd' => '50.0000',
                'expenses' => [
                    ['status' => ActualExpenseStatus::Incurred->value, 'amount_egp' => '9000.00'],
                    ['status' => SaveDepartureOperationalCosts::UNANSWERED],
                ],
            ])
            ->assertHasNoActionErrors()
            ->assertNotified(__('admin.journey_departures.actual_costs_recorded_summary', [
                'expenses' => 1,
                'agreements' => 0,
                'unanswered' => 1,
            ]));
    }

    /** An unplanned cost belongs on the same sheet, not in a subsystem. */
    public function test_an_unplanned_expense_is_added_on_the_same_sheet(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'additional' => [
                ['label' => 'Boat hire', 'status' => 'incurred', 'amount_egp' => '2000.00'],
            ],
        ]);

        $expense = $departure->fresh()->expenses()->sole();

        $this->assertSame('Boat hire', $expense->label);
        $this->assertNull($expense->item_key, 'An unplanned cost is linked to no budgeted item.');
        $this->assertSame('2000.00', $expense->amount_egp);
    }

    /** An empty row the repeater offered and nobody filled in writes nothing. */
    public function test_an_empty_additional_row_is_ignored(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
            ],
            'additional' => [
                ['label' => null, 'status' => 'incurred', 'amount_egp' => null],
            ],
        ]);

        $this->assertSame(1, $departure->fresh()->expenses()->count());
    }

    // ── The five answers, and the absence of one ────────────────────────

    /**
     * Unanswered stays unanswered. No record, so the line is still *not
     * entered* and the realised cost is still unknown — which is the honest
     * answer and the whole reason the sheet does not default to zero.
     */
    public function test_an_unanswered_row_writes_nothing_and_keeps_the_cost_unknown(): void
    {
        [$departure] = $this->operation();

        $result = $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
                ['key' => 'item_meals', 'label' => 'Lunch', 'status' => SaveDepartureOperationalCosts::UNANSWERED],
            ],
        ]);

        $this->assertSame(1, $result['expenses']);
        $this->assertSame(1, $result['unanswered']);
        $this->assertSame(1, $departure->fresh()->expenses()->count());

        $lines = $this->linesByKey($departure);
        $this->assertSame(JourneyDepartureReconciliation::MISSING, $lines['item_meals']['state']);
        $this->assertNull(
            $this->actualCost($departure),
            'While anything is unanswered the realised cost is unknown, not a total that excludes it.',
        );
    }

    /** "Nobody has found out yet" is a state of its own, not an absence. */
    public function test_a_pending_row_is_recorded_as_a_known_open_question(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'pending'],
            ],
        ]);

        $lines = $this->linesByKey($departure);

        $this->assertSame(JourneyDepartureReconciliation::PENDING, $lines['item_permits']['state']);
        $this->assertNull($lines['item_permits']['actual_egp']);
        $this->assertNull($this->actualCost($departure));
    }

    /** A real zero is an answer: the service was used and cost nothing. */
    public function test_an_explicit_zero_is_recorded_as_a_confirmed_nothing(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '0.00'],
                ['key' => 'item_meals', 'label' => 'Lunch', 'status' => 'incurred', 'amount_egp' => '1800.00'],
            ],
        ]);

        $lines = $this->linesByKey($departure);

        $this->assertSame(JourneyDepartureReconciliation::CONFIRMED_ZERO, $lines['item_permits']['state']);
        // Answered, so the total is a figure: 8 500 + 1 200 + 0 + 1 800.
        $this->assertSame('11500.00', $this->actualCost($departure));
    }

    /** "It never happened" is a different answer, and also resolves. */
    public function test_a_not_incurred_row_resolves_without_contributing(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'not_incurred'],
                ['key' => 'item_meals', 'label' => 'Lunch', 'status' => 'not_incurred'],
            ],
        ]);

        $lines = $this->linesByKey($departure);

        $this->assertSame(JourneyDepartureReconciliation::NOT_INCURRED, $lines['item_permits']['state']);
        $this->assertSame('9700.00', $this->actualCost($departure), 'Only the two agreed fees remain.');
    }

    /** A figure left beside an answer that carries none is dropped, not refused. */
    public function test_an_amount_left_beside_a_not_incurred_answer_is_dropped(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                // The administrator typed 4 000, then changed the answer.
                // The repeater keeps the hidden input's last value.
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'not_incurred', 'amount_egp' => '4000.00'],
            ],
        ]);

        $expense = $departure->fresh()->expenses()->sole();

        $this->assertSame(ActualExpenseStatus::NotIncurred, $expense->status);
        $this->assertNull($expense->amount_egp);
    }

    /** A second save corrects the first rather than colliding with it. */
    public function test_saving_the_sheet_again_corrects_the_figures(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
            ],
        ]);

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9500.00'],
            ],
        ]);

        $this->assertSame(1, $departure->fresh()->expenses()->count(), 'One row per budgeted item.');
        $this->assertSame('9500.00', $departure->fresh()->expenses()->sole()->amount_egp);
    }

    // ── All or nothing ──────────────────────────────────────────────────

    /** A refusal anywhere in the submission rolls back the whole of it. */
    public function test_an_invalid_row_rolls_the_whole_submission_back(): void
    {
        [$departure] = $this->operation();

        try {
            $this->save($departure, [
                'egp_per_usd' => '50.0000',
                'expenses' => [
                    ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
                    // Incurred with no figure: the action refuses it.
                    ['key' => 'item_meals', 'label' => 'Lunch', 'status' => 'incurred', 'amount_egp' => null],
                ],
            ]);
            $this->fail('An incurred line with no amount must be refused.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertSame(
            0,
            $departure->fresh()->expenses()->count(),
            'A half-saved cost sheet reads as a complete one, so nothing is saved.',
        );
    }

    /** Nothing entered saves nothing, and says so. */
    public function test_a_sheet_with_nothing_on_it_is_refused(): void
    {
        [$departure] = $this->operation();

        $this->expectException(JourneyDepartureException::class);

        $this->save($departure, ['egp_per_usd' => '50.0000', 'expenses' => []]);
    }

    // ── The two agreements, from the same form ──────────────────────────

    /**
     * The driver and the ONE combined fee covering the vehicle and the
     * driving, agreed in the same place as the rest of the day's costs — and
     * written to the one column that owns them.
     */
    public function test_the_transportation_agreement_is_made_from_the_sheet(): void
    {
        [$departure] = $this->operation(crewed: false);
        $driver = Driver::factory()->create();

        $result = $this->save($departure, [
            'transportation' => [
                'driver_id' => $driver->getKey(),
                'fee_amount' => '8500.00',
                'fee_notes' => 'Agreed with Hany on the telephone.',
            ],
        ]);

        $fresh = $departure->fresh();

        $this->assertSame(1, $result['agreements']);
        $this->assertSame($driver->getKey(), $fresh->driver_id);
        $this->assertSame('8500.00', $fresh->agreed_transportation_fee_egp);
        // One amount, and no second one anywhere: there is no actual vehicle
        // cost and no driver wage on this departure.
        $lines = $this->linesByKey($departure);
        $this->assertSame('8500.00', $lines[JourneyDepartureReconciliation::TRANSPORTATION]['actual_egp']);
        $this->assertSame(
            0,
            $fresh->expenses()->whereNotNull('item_key')->count(),
            'The transportation fee is never also an expense row.',
        );
    }

    /** The guide's fee, where one applies, in the same submission. */
    public function test_the_guide_agreement_is_made_from_the_sheet(): void
    {
        [$departure] = $this->operation(crewed: false);
        $guide = TourGuide::factory()->create();

        $this->save($departure, [
            'guide' => ['tour_guide_id' => $guide->getKey(), 'fee_amount' => '1200.00'],
        ]);

        $fresh = $departure->fresh();

        $this->assertSame($guide->getKey(), $fresh->tour_guide_id);
        $this->assertSame('1200.00', $fresh->agreed_guide_fee_egp);
    }

    /** The crew and the costs in one act, which is the workflow. */
    public function test_the_crew_and_the_costs_are_saved_together(): void
    {
        [$departure] = $this->operation(crewed: false);
        $driver = Driver::factory()->create();
        $guide = TourGuide::factory()->create();

        $result = $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'transportation' => ['driver_id' => $driver->getKey(), 'fee_amount' => '8500.00'],
            'guide' => ['tour_guide_id' => $guide->getKey(), 'fee_amount' => '1200.00'],
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
                ['key' => 'item_meals', 'label' => 'Lunch', 'status' => 'incurred', 'amount_egp' => '1800.00'],
            ],
        ]);

        $this->assertSame(2, $result['agreements']);
        $this->assertSame(2, $result['expenses']);
        $this->assertSame('20500.00', $this->actualCost($departure));
    }

    /** An unchanged agreement is not written again, nor logged again. */
    public function test_an_unchanged_agreement_is_not_reapplied(): void
    {
        [$departure] = $this->operation();

        $result = $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'transportation' => [
                'driver_id' => $departure->driver_id,
                'fee_amount' => $departure->agreed_transportation_fee_egp,
                'fee_notes' => $departure->transportation_fee_notes,
            ],
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
            ],
        ]);

        $this->assertSame(0, $result['agreements']);
        $this->assertSame(
            0,
            $departure->activities()->where('description', 'journey_departure.driver_assigned')->count(),
            'Re-saving an unchanged fee must not record a decision nobody made.',
        );
    }

    // ── The conditional guide ───────────────────────────────────────────

    /** A journey that runs with a driver alone has no guide section at all. */
    public function test_the_guide_section_is_absent_where_no_guide_applies(): void
    {
        $journey = $this->publishedJourney();
        $journey->forceFill(['guide_service_item_key' => null])->save();
        [$departure] = $this->operation($journey->fresh(), crewed: false);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalDontSee(__('admin.journey_departures.cost_sheet_guide'));
    }

    /** And a guide fee cannot be agreed on it from here either. */
    public function test_a_guide_fee_cannot_be_agreed_where_no_guide_applies(): void
    {
        $journey = $this->publishedJourney();
        $journey->forceFill(['guide_service_item_key' => null])->save();
        [$departure] = $this->operation($journey->fresh(), crewed: false);
        $guide = TourGuide::factory()->create();

        $this->expectException(JourneyDepartureException::class);

        $this->save($departure, [
            'guide' => ['tour_guide_id' => $guide->getKey(), 'fee_amount' => '1200.00'],
        ]);
    }

    /** Where a guide does apply, the section is there. */
    public function test_the_guide_section_is_present_where_a_guide_applies(): void
    {
        [$departure] = $this->operation(crewed: false);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalSee(__('admin.journey_departures.cost_sheet_guide'));
    }

    // ── Counted once ────────────────────────────────────────────────────

    /**
     * Two bookings, one van, one driver, one guide. The fees are per
     * departure and the sheet does not multiply them by the parties on
     * board.
     */
    public function test_the_two_fees_are_counted_once_on_a_merged_departure(): void
    {
        [$departure, $journey] = $this->operation();

        JourneyBooking::factory()->for($journey)->travellingOn($this->date)->create([
            'journey_departure_id' => $departure->getKey(),
            'booking_type' => JourneyBookingType::Group,
            'adults_count' => 4,
            'children_count' => 0,
            'original_price_amount' => '600.00',
            'status' => JourneyBookingStatus::Confirmed,
        ]);

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
                ['key' => 'item_meals', 'label' => 'Lunch', 'status' => 'incurred', 'amount_egp' => '1800.00'],
            ],
        ]);

        $lines = $this->linesByKey($departure);

        $this->assertCount(
            1,
            array_filter($lines, fn (array $line): bool => $line['source'] === JourneyDepartureReconciliation::SOURCE_TRANSPORTATION),
        );
        $this->assertCount(
            1,
            array_filter($lines, fn (array $line): bool => $line['source'] === JourneyDepartureReconciliation::SOURCE_GUIDE),
        );
        // 8 500 + 1 200 + 9 000 + 1 800, the fees once each over eight
        // travellers.
        $this->assertSame('20500.00', $this->actualCost($departure));
    }

    // ── The same-day driver warning ─────────────────────────────────────

    /**
     * The warning answers the driver being CHOSEN, not the one already
     * saved — otherwise an administrator putting a driver on a second
     * departure sees nothing until after they have done it.
     *
     * Advisory throughout: the save is not refused.
     */
    public function test_choosing_a_driver_who_is_already_out_that_day_warns_before_the_save(): void
    {
        [$departure, $journey] = $this->operation();
        $driver = Driver::factory()->create();

        JourneyDeparture::factory()->for($journey)->on($this->date)->create([
            'driver_id' => $driver->getKey(),
            'agreed_transportation_fee_egp' => '8000.00',
        ]);

        $this->actingAs($this->journeyAdmin(), 'admin');

        $warning = __('admin.journey_departures.driver_same_day_warning', ['count' => 1]);

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalDontSee($warning)
            ->setActionData(['transportation' => ['driver_id' => $driver->getKey(), 'fee_amount' => '8500.00']])
            ->assertMountedActionModalSee($warning)
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame($driver->getKey(), $departure->fresh()->driver_id, 'A warning is not a refusal.');
    }

    // ── Permissions, independently ──────────────────────────────────────

    /**
     * A unified form must not become a single broad authority. The sections
     * an administrator may not act on are not rendered for them.
     */
    public function test_an_administrator_who_may_only_record_expenses_gets_no_agreement_sections(): void
    {
        [$departure] = $this->operation(crewed: false);
        $recorder = $this->adminWith(
            'journey_departures.view',
            'journey_departures.record_expenses',
            'journey_bookings.view_financials',
        );
        $this->actingAs($recorder, 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalSee(__('admin.journey_departures.cost_sheet_expenses'))
            ->assertMountedActionModalDontSee(__('admin.journey_departures.cost_sheet_transportation'))
            ->assertMountedActionModalDontSee(__('admin.journey_departures.cost_sheet_guide'));
    }

    /** And a payload carrying one anyway is refused on the way in. */
    public function test_a_crafted_agreement_block_is_refused(): void
    {
        [$departure] = $this->operation(crewed: false);
        $recorder = $this->adminWith('journey_departures.view', 'journey_departures.record_expenses');
        $driver = Driver::factory()->create();

        try {
            $this->save($departure, [
                'transportation' => ['driver_id' => $driver->getKey(), 'fee_amount' => '1.00'],
            ], $recorder);
            $this->fail('An administrator who may not assign a driver must not agree a fee through this form.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertNull($departure->fresh()->driver_id);
        $this->assertNull($departure->fresh()->agreed_transportation_fee_egp);
    }

    /** The other way round: an assigner may not record what the day cost. */
    public function test_an_administrator_who_may_only_assign_a_driver_gets_no_expense_section(): void
    {
        [$departure] = $this->operation(crewed: false);
        $dispatcher = $this->adminWith('journey_departures.view', 'journey_bookings.assign_driver');
        $this->actingAs($dispatcher, 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalSee(__('admin.journey_departures.cost_sheet_transportation'))
            ->assertMountedActionModalDontSee(__('admin.journey_departures.cost_sheet_expenses'));
    }

    /** A crafted expense row from such an administrator is refused. */
    public function test_a_crafted_expense_row_is_refused(): void
    {
        [$departure] = $this->operation();
        $dispatcher = $this->adminWith('journey_departures.view', 'journey_bookings.assign_driver');

        try {
            $this->save($departure, [
                'egp_per_usd' => '50.0000',
                'expenses' => [
                    ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '1.00'],
                ],
            ], $dispatcher);
            $this->fail('Recording what the day cost is its own permission.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertSame(0, $departure->fresh()->expenses()->count());
    }

    /** Nobody without any of the three sees the action at all. */
    public function test_the_action_is_hidden_from_an_administrator_with_none_of_the_three(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->adminWith('journey_departures.view'), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->assertActionHidden('recordDepartureCosts');
    }

    // ── After the departure has run ─────────────────────────────────────

    /**
     * Receipts arrive late, so a completed operation still takes expenses —
     * but its agreements are history and are no longer offered.
     */
    public function test_a_completed_departure_still_takes_expenses_but_no_agreements(): void
    {
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)
            ->on(now()->subDay()->toDateString())
            ->completed()
            ->create();
        JourneyBooking::factory()->for($journey)->travellingOn(now()->subDay()->toDateString())->create([
            'journey_departure_id' => $departure->getKey(),
            'booking_type' => JourneyBookingType::Group,
            'adults_count' => 4,
            'children_count' => 0,
            'original_price_amount' => '600.00',
            'status' => JourneyBookingStatus::Completed,
        ]);

        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->mountAction('recordDepartureCosts')
            ->assertMountedActionModalSee(__('admin.journey_departures.cost_sheet_expenses'))
            ->assertMountedActionModalDontSee(__('admin.journey_departures.cost_sheet_transportation'));
    }

    /** The reporting rate this operation was reported at cannot be moved. */
    public function test_the_reporting_rate_is_immutable_once_established(): void
    {
        [$departure] = $this->operation();

        $this->save($departure, [
            'egp_per_usd' => '50.0000',
            'expenses' => [
                ['key' => 'item_permits', 'label' => 'Attraction permits', 'status' => 'incurred', 'amount_egp' => '9000.00'],
            ],
        ]);

        $this->assertSame('50.0000', $departure->fresh()->reporting_egp_per_usd);

        try {
            $this->save($departure, [
                'egp_per_usd' => '60.0000',
                'expenses' => [
                    ['key' => 'item_meals', 'label' => 'Lunch', 'status' => 'incurred', 'amount_egp' => '1800.00'],
                ],
            ]);
            $this->fail('A historical margin must not be rewritten by a later rate.');
        } catch (JourneyDepartureException) {
            // Expected.
        }

        $this->assertSame('50.0000', $departure->fresh()->reporting_egp_per_usd);
        $this->assertSame(1, $departure->fresh()->expenses()->count());
    }

    // ── Identity comes from the server ──────────────────────────────────

    /**
     * The form says what a cost WAS. It does not get to say what it was FOR:
     * a row naming a line this departure does not incur is dropped rather
     * than written against it.
     */
    public function test_a_row_naming_an_inapplicable_line_is_ignored_by_the_panel(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->callAction('recordDepartureCosts', [
                'egp_per_usd' => '50.0000',
                'expenses' => [
                    ['status' => ActualExpenseStatus::Incurred->value, 'amount_egp' => '9000.00'],
                    // A crafted identity on the second row. The server reads
                    // the amount and the answer; what the row is FOR comes
                    // from its own sheet, so the invented key is nothing.
                    [
                        'key' => 'item_invented',
                        'label' => 'Invented',
                        'status' => ActualExpenseStatus::Incurred->value,
                        'amount_egp' => '1800.00',
                    ],
                ],
            ])
            ->assertHasNoActionErrors();

        $expenses = $departure->fresh()->expenses;

        $this->assertCount(2, $expenses);
        $this->assertSame(
            ['item_meals', 'item_permits'],
            $expenses->pluck('item_key')->sort()->values()->all(),
            'Both rows were written against the sheet\'s own lines; nothing was written against the invented one.',
        );
        $this->assertNotContains('Invented', $expenses->pluck('label')->all());
    }

    /**
     * The label on a recorded line is the one the server resolved from the
     * journey's configuration, not a string the form sent.
     */
    public function test_the_recorded_label_comes_from_the_journeys_own_configuration(): void
    {
        [$departure] = $this->operation();
        $this->actingAs($this->journeyAdmin(), 'admin');

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->getKey()])
            ->callAction('recordDepartureCosts', [
                'egp_per_usd' => '50.0000',
                'expenses' => [
                    ['status' => ActualExpenseStatus::Incurred->value, 'amount_egp' => '9000.00'],
                    ['status' => SaveDepartureOperationalCosts::UNANSWERED],
                ],
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Attraction permits', $departure->fresh()->expenses()->sole()->label);
    }
}
