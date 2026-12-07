<?php

namespace Database\Factories;

use App\Enums\Journeys\ActualExpenseStatus;
use App\Models\Admin;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JourneyDepartureExpense>
 */
class JourneyDepartureExpenseFactory extends Factory
{
    protected $model = JourneyDepartureExpense::class;

    /**
     * One real expense incurred running a departure, in EGP.
     *
     * Unplanned by default — no `item_key` — because that is the state with
     * no dependency on a particular journey's configuration. A fixture that
     * wants to answer a budgeted line names it with forItem().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'journey_departure_id' => JourneyDeparture::factory(),
            'item_key' => null,
            'label' => 'Boat hire',
            'status' => ActualExpenseStatus::Incurred,
            'amount_egp' => '1000.00',
            'incurred_on' => now()->subDay()->toDateString(),
            'notes' => null,
            'recorded_by_admin_id' => Admin::factory(),
        ];
    }

    /** Answers one of the journey's budgeted expenses, by its stable key. */
    public function forItem(string $itemKey, string $label): static
    {
        return $this->state(fn (array $attributes): array => [
            'item_key' => $itemKey,
            'label' => $label,
        ]);
    }

    /**
     * Nobody has established what this cost.
     *
     * Not a zero: a departure holding one of these has an unknown actual
     * cost, which is the honest answer and the reason this state exists.
     */
    public function pending(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ActualExpenseStatus::Pending,
            'amount_egp' => null,
        ]);
    }

    /** The service was not used at all — an answer, and not a gap. */
    public function notIncurred(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ActualExpenseStatus::NotIncurred,
            'amount_egp' => null,
        ]);
    }
}
