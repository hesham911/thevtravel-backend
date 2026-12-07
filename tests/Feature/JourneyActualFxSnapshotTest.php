<?php

namespace Tests\Feature;

use App\Actions\Journeys\RecordDepartureExpense;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Filament\Resources\JourneyDepartureResource\Pages\ViewJourneyDeparture;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Journeys\Concerns\RecordsJourneyBookings;
use Tests\TestCase;

/**
 * The rate an operation's pounds are reported in dollars at is fixed ONCE,
 * on the departure, and never read live again.
 *
 * Everything the business agrees in Egypt is agreed in pounds: the combined
 * transportation fee, the guide's fee, every expense on the day. What the
 * customer pays is dollars. Reporting therefore needs a rate, and the only
 * honest one is the rate in force when the operation was reported — not
 * today's. When the figure was read live from the configured setting, last
 * March's margin moved every time the office updated the rate, so a closed
 * month's reported profit was never the same twice.
 */
class JourneyActualFxSnapshotTest extends TestCase
{
    use RecordsJourneyBookings, RefreshDatabase;

    /**
     * A real operation: one party of four, and the crew it was arranged
     * with.
     *
     * Crewed deliberately. The realised cost is the two agreed EGP fees plus
     * the expenses recorded on the day, and it is reported as unknown while
     * either fee is missing — so a departure with no crew has no cost figure
     * for these tests to hold stable.
     */
    private function departure(): JourneyDeparture
    {
        $this->seedPermissions();
        $journey = $this->publishedJourney();
        $departure = JourneyDeparture::factory()->for($journey)->crewed('1000.00', '2000.00')->create();
        JourneyBooking::factory()->for($journey)->create([
            'journey_departure_id' => $departure->id, 'adults_count' => 4,
            'original_price_amount' => '600.00', 'booking_type' => 'group',
        ]);

        return $departure;
    }

    /** @param  array<string, mixed>  $data */
    private function recordExpense(JourneyDeparture $departure, array $data): void
    {
        app(RecordDepartureExpense::class)->handle($departure, $this->journeyAdmin(), $data + [
            'item_key' => 'item_permits',
            'label' => 'Site permits',
            'status' => ActualExpenseStatus::Incurred,
        ]);
    }

    public function test_recording_an_expense_fixes_the_rate_and_later_configuration_cannot_move_it(): void
    {
        $departure = $this->departure();
        $this->configureExchangeRate('50.0000');

        $this->recordExpense($departure, ['amount_egp' => '21000.00']);
        // And the journey's remaining budgeted expenses answered: a realised
        // total is complete only once every applicable expense has been
        // entered or explicitly answered.
        $this->confirmNothingFurtherWasIncurred($departure);

        $before = app(JourneyDepartureCosting::class)->for($departure->fresh());
        // 1 000 transport + 2 000 guide + 21 000 permits = 24 000 EGP, at 50.
        $this->assertSame('24000.00', $before->actualCostEgp());
        $this->assertSame('480.00', $before->actualCostUsd());
        $this->assertSame('120.00', $before->actualProfitUsd());
        $this->assertSame('50.0000', $departure->fresh()->reporting_egp_per_usd);

        // The office updates the rate. Nothing about the morning changed, so
        // nothing about what it cost may change either.
        $this->configureExchangeRate('60.0000');

        $after = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertSame('24000.00', $after->actualCostEgp());
        $this->assertSame('480.00', $after->actualCostUsd());
        $this->assertSame('120.00', $after->actualProfitUsd());
        $this->assertSame('50.0000', $after->reportingEgpPerUsd);
    }

    public function test_the_fixed_rate_cannot_be_replaced_by_a_later_recording(): void
    {
        $departure = $this->departure();
        $this->configureExchangeRate('50.0000');
        $this->recordExpense($departure, ['amount_egp' => '21000.00']);

        $this->expectException(JourneyDepartureException::class);

        $this->recordExpense($departure, [
            'label' => 'Boat hire', 'amount_egp' => '1000.00', 'egp_per_usd' => '60.0000',
        ]);
    }

    public function test_an_expense_nobody_has_established_keeps_the_realised_cost_unknown(): void
    {
        $departure = $this->departure();
        $this->configureExchangeRate('50.0000');

        // An invoice the office knows is coming and has not seen. Recording
        // it as zero would report a profit the operation has not made.
        $this->recordExpense($departure, [
            'label' => 'Site permits', 'status' => ActualExpenseStatus::Pending,
        ]);

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        $this->assertNull($economics->actualCostEgp());
        $this->assertNull($economics->actualCostUsd());
        $this->assertNull($economics->actualProfitUsd());
        $this->assertTrue($economics->hasUnresolvedExpenses);
        // Named, so an operator knows which cost to go and find out.
        $this->assertContains('Site permits', $economics->unresolvedExpenseLabels);
        $this->assertContains(
            __('admin.journey_departures.unresolved_expenses_warning', [
                'expenses' => implode(', ', $economics->unresolvedExpenseLabels),
            ]),
            $economics->warnings,
        );
    }

    public function test_an_expense_that_was_not_incurred_is_settled_at_nothing_rather_than_unknown(): void
    {
        $departure = $this->departure();
        $this->configureExchangeRate('50.0000');
        $this->recordExpense($departure, ['amount_egp' => '21000.00']);
        $this->recordExpense($departure, [
            'item_key' => 'item_meals', 'label' => 'Lunch (not taken)', 'status' => ActualExpenseStatus::NotIncurred,
        ]);
        $this->confirmNothingFurtherWasIncurred($departure);

        $economics = app(JourneyDepartureCosting::class)->for($departure->fresh());
        // Answered, and the answer is nothing: the total is complete.
        $this->assertFalse($economics->hasUnresolvedExpenses);
        $this->assertSame('24000.00', $economics->actualCostEgp());
    }

    public function test_the_departure_screen_shows_the_rate_the_operation_was_reported_at(): void
    {
        $departure = $this->departure();
        $this->configureExchangeRate('50.0000');
        $this->recordExpense($departure, ['amount_egp' => '21000.00']);
        $this->configureExchangeRate('60.0000');

        $this->actingAs($this->journeyAdmin(), 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->id])
            ->assertOk()
            ->assertSee('50.0000')
            ->assertSee('$480.00');
    }

    public function test_filament_records_an_itemised_expense_against_the_operation(): void
    {
        $departure = $this->departure();
        $this->configureExchangeRate('50.0000');
        $this->actingAs($this->journeyAdmin(), 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ViewJourneyDeparture::class, ['record' => $departure->id])
            ->callAction('recordDepartureCosts', [
                'egp_per_usd' => '50.0000',
                // An unplanned cost, entered on the same sheet as the
                // budgeted ones rather than through a form of its own.
                'additional' => [
                    [
                        'label' => 'Site permits',
                        'status' => ActualExpenseStatus::Incurred->value,
                        'amount_egp' => '21000.00',
                    ],
                ],
            ])->assertHasNoActionErrors()->assertNotified();

        $expense = $departure->fresh()->expenses()->sole();
        $this->assertSame('Site permits', $expense->label);
        $this->assertSame('21000.00', $expense->amount_egp);
        $this->assertSame(ActualExpenseStatus::Incurred, $expense->status);
        $this->assertSame('50.0000', $departure->fresh()->reporting_egp_per_usd);
    }
}
