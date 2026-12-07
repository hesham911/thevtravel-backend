<?php

namespace App\Actions\Journeys;

use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Services\Journeys\JourneyExtras;
use App\Support\Pricing\Egp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Records, or corrects, one real expense incurred running a departure.
 *
 * Itemised, because the budget is. An administrator defines whatever expense
 * items a journey really has, so the realised side has to answer line by
 * line: four fixed columns and a bucket called "extra" meant the actual cost
 * could never be compared with the budget it existed to test, and that
 * comparison is the only reason to record actual costs at all.
 *
 * What may NOT be recorded here
 * -----------------------------
 * The combined transportation fee and the guide fee. Each is an agreed
 * obligation on the departure with its own settlement record, and entering
 * either again as an expense would subtract the same money twice — the exact
 * defect this correction exists to remove. There is no separate vehicle
 * expense either: the vehicle and the driver are one agreed amount.
 *
 * Unknown is not zero
 * -------------------
 * The status says what is actually known. An expense left as Pending keeps
 * the departure's realised cost — and therefore its actual profit —
 * unknown, which is the honest answer. Reading an unestablished cost as zero
 * reports a profit the company has not made, and because it reads as good
 * news nobody questions it. An amount is required for an Incurred line and
 * refused for the other two, so the two can never drift apart.
 *
 * A confirmed 0.00 is allowed and meaningful: it says the service was used
 * and cost nothing, which is different from not using it and different
 * again from not knowing.
 *
 * The rate
 * --------
 * Pounds have to become dollars somewhere for the operation's margin to be
 * reported beside revenue. The rate is recorded on the departure the first
 * time anything here needs it and is immutable afterwards, so a later change
 * to the configured rate cannot rewrite a historical report, and two figures
 * on the same departure can never be converted at two different rates.
 *
 * Correctable, unlike a collection. An expense figure is a statement of fact
 * that may turn out wrong; a customer collection is evidence that money
 * moved. The first is amended with a trail, the second never is.
 *
 * Allowed after completion, deliberately: receipts arrive late, and
 * requiring a completed operation to be reopened to record an ordinary
 * expense would mean reopening a closed record as routine. Only cancellation
 * closes this off.
 */
class RecordDepartureExpense
{
    /**
     * @param  array{
     *     item_key?: string|null,
     *     label?: string|null,
     *     status?: ActualExpenseStatus|string|null,
     *     amount_egp?: numeric-string|float|int|null,
     *     incurred_on?: string|null,
     *     notes?: string|null,
     *     egp_per_usd?: numeric-string|float|int|null,
     *     cost_notes?: string|null,
     * }  $data
     */
    public function handle(
        JourneyDeparture $departure,
        Admin $admin,
        array $data = [],
        ?JourneyDepartureExpense $expense = null,
    ): JourneyDepartureExpense {
        if (! $admin->can('recordExpenses', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        return DB::transaction(function () use ($departure, $admin, $data, $expense): JourneyDepartureExpense {
            $departure->refreshForUpdate();

            if ($departure->status === JourneyDepartureStatus::Cancelled) {
                throw new JourneyDepartureException(__('admin.journey_departure_expenses.error_departure_cancelled'));
            }

            if ($expense !== null && $expense->journey_departure_id !== $departure->getKey()) {
                // Moving an expense between operations would move money
                // between two margin reports.
                throw JourneyDepartureException::unauthorized();
            }

            $status = $this->statusFrom($data['status'] ?? $expense?->status);
            $itemKey = $this->itemKeyFrom($data, $expense);

            // The agreed obligations are not expenses here. The combined
            // transportation fee and the guide's fee each live on the
            // departure, entered once with the agreement that created them,
            // and recording either again would subtract the same money
            // twice. Refused rather than warned about: a warning around a
            // duplicate entry path leaves the duplicate entry path.
            if (! app(JourneyDepartureReconciliation::class)->isEnterableAsExpense($departure, $itemKey)) {
                throw new JourneyDepartureException(
                    __('admin.journey_departure_expenses.error_settled_as_obligation')
                );
            }
            $label = $this->labelFrom($data, $expense, $departure, $itemKey);
            $amount = $this->amountFor($status, $data, $expense);

            $this->establishReportingRate($departure, $admin, $data);

            $attributes = [
                'item_key' => $itemKey,
                'label' => $label,
                'status' => $status,
                'amount_egp' => $amount,
                'incurred_on' => $data['incurred_on'] ?? $expense?->incurred_on,
                'notes' => $data['notes'] ?? $expense?->notes,
                'recorded_by_admin_id' => $admin->getKey(),
            ];

            $previous = $expense?->only(['item_key', 'label', 'status', 'amount_egp']);

            try {
                if ($expense === null) {
                    $expense = $departure->expenses()->create($attributes);
                } else {
                    $expense->fill($attributes)->save();
                }
            } catch (UniqueConstraintViolationException) {
                // One actual line per budgeted item, enforced by the index
                // rather than by a check two concurrent submissions would
                // both pass.
                throw new JourneyDepartureException(__('admin.journey_departure_expenses.error_duplicate_item'));
            }

            $departure->forceFill([
                'actual_cost_notes' => $data['cost_notes'] ?? $departure->actual_cost_notes,
                'actual_costs_recorded_at' => $departure->actual_costs_recorded_at ?? now(),
                'updated_by_admin_id' => $admin->getKey(),
            ])->save();

            $departure->load('expenses');

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'expense_id' => $expense->getKey(),
                    'item_key' => $itemKey,
                    'label' => $label,
                    'status' => $status->value,
                    'amount_egp' => $amount,
                    'currency' => Egp::CURRENCY,
                    'previous' => $previous,
                    // Null while anything is unresolved, and said so in the
                    // trail rather than shown as a total that happens to
                    // exclude what nobody has found out.
                    'actual_expenses_egp' => $departure->actualExpensesEgp(),
                ])
                ->log('journey_departure.expense_recorded');

            return $expense->refresh();
        });
    }

    /**
     * Removes an expense line recorded in error.
     *
     * Deleting a line is not the same as saying it cost nothing — that is
     * what an Incurred 0.00 is for. This is for a line that should never
     * have been there.
     */
    public function remove(JourneyDeparture $departure, Admin $admin, JourneyDepartureExpense $expense): void
    {
        if (! $admin->can('recordExpenses', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        DB::transaction(function () use ($departure, $admin, $expense): void {
            $departure->refreshForUpdate();

            if ($expense->journey_departure_id !== $departure->getKey()) {
                throw JourneyDepartureException::unauthorized();
            }

            $removed = $expense->only(['item_key', 'label', 'status', 'amount_egp']);
            $expense->delete();
            $departure->load('expenses');

            activity('journeys')
                ->performedOn($departure)
                ->causedBy($admin)
                ->withProperties([
                    'reference' => $departure->reference,
                    'removed' => $removed,
                    'actual_expenses_egp' => $departure->actualExpensesEgp(),
                ])
                ->log('journey_departure.expense_removed');
        });
    }

    private function statusFrom(ActualExpenseStatus|string|null $given): ActualExpenseStatus
    {
        if ($given instanceof ActualExpenseStatus) {
            return $given;
        }

        // Pending by default: the state that leaves the realised cost
        // honestly unknown rather than quietly complete.
        return filled($given) ? ActualExpenseStatus::from($given) : ActualExpenseStatus::Pending;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function itemKeyFrom(array $data, ?JourneyDepartureExpense $expense): ?string
    {
        if (array_key_exists('item_key', $data)) {
            return filled($data['item_key']) ? (string) $data['item_key'] : null;
        }

        return $expense?->item_key;
    }

    /**
     * The description, frozen onto the row.
     *
     * Taken from the caller, or from the budgeted item's current label when
     * the line is linked to one and nobody typed anything. Resolved ONCE,
     * here: a report that looked the label up each time it was read would
     * change its own history when the item was renamed, and would say
     * nothing at all once the item was deleted.
     *
     * @param  array<string, mixed>  $data
     */
    private function labelFrom(array $data, ?JourneyDepartureExpense $expense, JourneyDeparture $departure, ?string $itemKey): string
    {
        $label = $data['label'] ?? $expense?->label;

        if (filled($label)) {
            return (string) $label;
        }

        if ($itemKey !== null) {
            $resolved = app(JourneyExtras::class)->labelFor($departure->journey, $itemKey);

            if (filled($resolved)) {
                return $resolved;
            }
        }

        throw new JourneyDepartureException(__('admin.journey_departure_expenses.error_label_required'));
    }

    /**
     * The amount, constrained to the status so the two can never disagree.
     *
     * @param  array<string, mixed>  $data
     */
    private function amountFor(ActualExpenseStatus $status, array $data, ?JourneyDepartureExpense $expense): ?string
    {
        $given = array_key_exists('amount_egp', $data) ? $data['amount_egp'] : $expense?->amount_egp;
        $amount = Egp::parse($given);

        if ($status->requiresAmount()) {
            if ($amount === null) {
                throw new JourneyDepartureException(__('admin.journey_departure_expenses.error_amount_required'));
            }

            return $amount;
        }

        if ($amount !== null) {
            // Refused rather than silently dropped: a figure typed beside
            // "not established" means the person meant one of the two and
            // the system cannot know which.
            throw new JourneyDepartureException(__('admin.journey_departure_expenses.error_amount_not_allowed'));
        }

        return null;
    }

    /**
     * Fixes the rate this operation's pounds are reported in dollars at.
     *
     * Set once, on the first expense, and immutable afterwards. The same
     * refusals the previous fixed-column path used, kept deliberately: a
     * recorded cost with no rate cannot be reported at all, and a rate that
     * could be changed later would let a historical margin be rewritten
     * without anybody editing a figure.
     *
     * @param  array<string, mixed>  $data
     */
    private function establishReportingRate(JourneyDeparture $departure, Admin $admin, array $data): void
    {
        $given = Egp::parseRate($data['egp_per_usd'] ?? null);

        if ($departure->reporting_egp_per_usd !== null) {
            if ($given !== null && $given !== $departure->reporting_egp_per_usd) {
                throw new JourneyDepartureException(__('admin.journey_departures.actual_fx_immutable'));
            }

            return;
        }

        // The configured rate is a legitimate answer — it is the rate in
        // force today — but it is COPIED onto the departure here rather than
        // read live from then on, which is what makes the report historical.
        $rate = $given ?? $departure->reportingRate();

        if ($rate === null
            || bccomp($rate, '0', Egp::RATE_SCALE) <= 0
            || bccomp($rate, '99999999.9999', Egp::RATE_SCALE) > 0) {
            throw new JourneyDepartureException(__('admin.journey_departures.actual_fx_required'));
        }

        $departure->forceFill([
            'reporting_egp_per_usd' => $rate,
            'updated_by_admin_id' => $admin->getKey(),
        ])->save();
    }
}
