<?php

namespace App\Services\Journeys;

use App\Enums\Journeys\ActualExpenseStatus;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use App\Support\Localization\LocalizedText;
use App\Support\Pricing\Egp;

/**
 * One departure's expenses, estimated beside actual, as a single list.
 *
 * The reason this exists
 * ----------------------
 * The expenses of one morning were being entered in three unrelated places
 * — the transportation fee when a driver was assigned, the guide's fee when
 * a guide was assigned, and everything else through a separate expense form
 * that offered every budgeted item including the guide. An administrator had
 * to remember which figures lived where, could enter the same money twice,
 * and had no way to see what had not been entered at all. A cost nobody
 * remembered simply never appeared, and the actual profit was reported as
 * though it did not exist.
 *
 * There are two expense contexts in this business and only two: what a
 * journey is BUDGETED to cost, configured once on the journey, and what one
 * DEPARTURE really cost, recorded once against that departure. This assembles
 * the second against the first.
 *
 * One line per real cost, whatever table it lives in
 * -------------------------------------------------
 * Internally the three sources stay as they are, because each is right:
 *
 *   transportation  `agreed_transportation_fee_egp` on the departure — one
 *                   combined amount for the vehicle AND the driver, agreed
 *                   with the driver when they are assigned.
 *   guide           `agreed_guide_fee_egp` on the departure, and only when
 *                   the journey's configuration says a guide applies.
 *   everything else one `journey_departure_expenses` row per configured item.
 *
 * What changes is that they are PRESENTED and reconciled as one list, each
 * line naming the single record that owns its amount. No line's money is
 * entered twice and none is counted twice: a line whose amount belongs to an
 * agreed obligation is read from that obligation and is never also an
 * expense row — `RecordDepartureExpense` refuses it.
 *
 * Nothing disappears
 * ------------------
 * Every applicable expense appears whether or not anybody has touched it.
 * An expense that has not been entered is a line in the state `missing`, not
 * an absence — which is the whole difference between a report that says
 * "this is not finished" and one that quietly reports a profit built on the
 * costs somebody happened to remember.
 *
 * Shared costs appear once. A per-departure expense is bought once for the
 * van however many bookings share it, so the estimate's per-booking
 * repetitions are folded back into one line per stable key.
 *
 * Four states, not a nullable amount
 * ----------------------------------
 *   missing         nobody has entered anything. Unresolved.
 *   pending         a line was opened and the amount is not established yet.
 *                   Unresolved, and deliberately distinct from missing: one
 *                   is an oversight, the other is a known open question.
 *   incurred        a real figure.
 *   confirmed_zero  a real figure that is 0.00 — the service was used and
 *                   cost nothing. An answer, and not the same as the next.
 *   not_incurred    the service was not used at all. Also an answer.
 *
 * Identity is the opaque key the configuration assigns, never a label. A
 * renamed expense is the same expense; a translated one certainly is.
 */
class JourneyDepartureReconciliation
{
    /** The transportation line's identity. Not a configured item: a column. */
    public const TRANSPORTATION = 'transportation';

    public const SOURCE_TRANSPORTATION = 'transportation';

    public const SOURCE_GUIDE = 'guide';

    public const SOURCE_EXPENSE = 'expense';

    public const MISSING = 'missing';

    public const PENDING = 'pending';

    public const INCURRED = 'incurred';

    public const CONFIRMED_ZERO = 'confirmed_zero';

    public const NOT_INCURRED = 'not_incurred';

    /** The states that answer the question. Everything else is a gap. */
    public const RESOLVED_STATES = [self::INCURRED, self::CONFIRMED_ZERO, self::NOT_INCURRED];

    public function __construct(private readonly JourneyExtras $extras) {}

    /**
     * This departure's expense lines, estimated beside actual.
     *
     * The budget is passed in by the caller that already has it — the frozen
     * snapshot for a completed operation, the live estimate for one being
     * planned — so neither side recomputes the other's work and a historical
     * reconciliation reads the budget that was frozen rather than today's
     * configuration.
     *
     * @param  array{vehicle_cost_egp?: string|null, lines?: list<array<string, mixed>>}|null  $budget
     * @return list<array<string, mixed>>
     */
    public function lines(JourneyDeparture $departure, ?array $budget = null): array
    {
        $departure->loadMissing(['journey', 'bookings', 'bookings.children', 'expenses']);

        $budget ??= $this->budgetFor($departure);
        $recorded = $this->recordedByItemKey($departure);
        $guideKey = $this->guideServiceKey($departure);
        $guideApplies = $departure->requiresGuideService();

        $lines = [$this->transportationLine($departure, $budget['vehicle_cost_egp'] ?? null)];

        foreach ($this->budgetedByKey($budget) as $key => $budgeted) {
            if ($key === $guideKey) {
                // The guide's fee is the agreed obligation, read from the
                // departure. A journey whose guide does not apply to this
                // departure has no line at all — not a zero, and not a gap.
                if ($guideApplies) {
                    $lines[] = $this->guideLine($departure, $budgeted);
                }

                continue;
            }

            $lines[] = $this->expenseLine($key, $budgeted, $recorded[$key] ?? null);
            unset($recorded[$key]);
        }

        // Anything recorded that the budget no longer offers. An expense
        // whose configured item was deleted after the fact is still money
        // that was spent, and dropping it here would remove it from the
        // actual cost of a morning that has already happened.
        foreach ($recorded as $key => $expense) {
            $lines[] = $this->expenseLine($key, null, $expense);
        }

        foreach ($departure->expenses as $expense) {
            if ($expense->item_key === null) {
                $lines[] = $this->unplannedLine($expense);
            }
        }

        return $lines;
    }

    /**
     * The lines still standing between this departure and a finished
     * financial report.
     *
     * @param  array<string, mixed>|null  $budget
     * @return list<array<string, mixed>>
     */
    public function unresolved(JourneyDeparture $departure, ?array $budget = null): array
    {
        return array_values(array_filter(
            $this->lines($departure, $budget),
            fn (array $line): bool => ! self::isResolved($line),
        ));
    }

    /**
     * Whether every applicable expense has been entered or explicitly
     * answered.
     *
     * The one question the actual profit depends on. While this is false the
     * actual cost is incomplete and is reported as incomplete, because the
     * alternative is a margin that silently excludes whatever nobody
     * remembered.
     *
     * @param  array<string, mixed>|null  $budget
     */
    public function isComplete(JourneyDeparture $departure, ?array $budget = null): bool
    {
        return $this->unresolved($departure, $budget) === [];
    }

    /** @param  array<string, mixed>  $line */
    public static function isResolved(array $line): bool
    {
        return in_array($line['state'] ?? self::MISSING, self::RESOLVED_STATES, true);
    }

    /**
     * The expense items this departure may still have an actual figure
     * entered against, as a select list.
     *
     * Only the applicable budgeted items that have no line yet, so the
     * administrator picks from what this departure actually incurs instead
     * of retyping the journey's configuration. The transportation fee and
     * the guide's fee are absent by construction: each is an agreed
     * obligation entered with its agreement, and offering either here is the
     * duplicate entry this correction removes.
     *
     * @return array<string, string>
     */
    public function enterableItemOptions(JourneyDeparture $departure): array
    {
        $options = [];

        foreach ($this->lines($departure) as $line) {
            if ($line['source'] !== self::SOURCE_EXPENSE
                || ! $line['planned']
                || $line['expense_id'] !== null) {
                continue;
            }

            $options[$line['key']] = $line['label'];
        }

        return $options;
    }

    /**
     * Whether this item key is one an expense row may be recorded against.
     *
     * False for the guide's service, whose amount is the agreed fee on the
     * departure. Recording it here as well would subtract the same money
     * twice, which is the defect this correction exists to remove.
     */
    public function isEnterableAsExpense(JourneyDeparture $departure, ?string $itemKey): bool
    {
        if ($itemKey === null) {
            // An unplanned expense: a real cost nobody budgeted for, which
            // belongs to this same workflow rather than a parallel one.
            return true;
        }

        return $itemKey !== self::TRANSPORTATION && $itemKey !== $this->guideServiceKey($departure);
    }

    // ── Line construction ────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function transportationLine(JourneyDeparture $departure, ?string $estimated): array
    {
        $agreed = $departure->agreed_transportation_fee_egp === null
            ? null
            : Egp::of($departure->agreed_transportation_fee_egp);

        return $this->line(
            key: self::TRANSPORTATION,
            source: self::SOURCE_TRANSPORTATION,
            label: __('admin.journey_departures.reconciliation_transportation'),
            basis: 'per_departure',
            quantity: 1,
            estimated: $estimated,
            actual: $agreed,
            state: $this->stateForAgreedFee($agreed),
            // The vehicle AND the driver, agreed as one amount when the
            // driver is assigned. Named so the screen can send an
            // administrator to the one place it is entered.
            entryPoint: 'driver_assignment',
            planned: $estimated !== null,
        );
    }

    /**
     * @param  array<string, mixed>  $budgeted
     * @return array<string, mixed>
     */
    private function guideLine(JourneyDeparture $departure, array $budgeted): array
    {
        $agreed = $departure->agreed_guide_fee_egp === null
            ? null
            : Egp::of($departure->agreed_guide_fee_egp);

        return $this->line(
            key: $budgeted['key'],
            source: self::SOURCE_GUIDE,
            label: $budgeted['label'],
            basis: $budgeted['basis'],
            quantity: $budgeted['quantity'],
            estimated: $budgeted['estimated_egp'],
            actual: $agreed,
            state: $this->stateForAgreedFee($agreed),
            entryPoint: 'guide_assignment',
            planned: true,
        );
    }

    /**
     * @param  array<string, mixed>|null  $budgeted
     * @return array<string, mixed>
     */
    private function expenseLine(string $key, ?array $budgeted, ?JourneyDepartureExpense $expense): array
    {
        return $this->line(
            key: $key,
            source: self::SOURCE_EXPENSE,
            // The description frozen onto the recorded line once there is
            // one — it is what the administrator actually wrote, and it
            // cannot be rewritten later by renaming the budgeted item — and
            // the budget's own name for the expense until then.
            label: $expense?->label ?? $budgeted['label'] ?? $key,
            basis: $budgeted['basis'] ?? null,
            quantity: $budgeted['quantity'] ?? 1,
            estimated: $budgeted['estimated_egp'] ?? null,
            actual: $expense?->status === ActualExpenseStatus::Incurred ? Egp::of($expense->amount_egp) : null,
            state: $this->stateForExpense($expense),
            entryPoint: 'departure_expense',
            planned: $budgeted !== null,
            expenseId: $expense?->getKey(),
        );
    }

    /** @return array<string, mixed> */
    private function unplannedLine(JourneyDepartureExpense $expense): array
    {
        return $this->line(
            key: 'expense:'.$expense->getKey(),
            source: self::SOURCE_EXPENSE,
            label: (string) $expense->label,
            basis: null,
            quantity: 1,
            // No estimate, and that is the point: an unplanned cost is one
            // the budget did not foresee. A zero estimate would read as a
            // budget of nothing rather than as no budget.
            estimated: null,
            actual: $expense->status === ActualExpenseStatus::Incurred ? Egp::of($expense->amount_egp) : null,
            state: $this->stateForExpense($expense),
            entryPoint: 'departure_expense',
            planned: false,
            expenseId: $expense->getKey(),
        );
    }

    /** @return array<string, mixed> */
    private function line(
        string $key,
        string $source,
        string $label,
        ?string $basis,
        int $quantity,
        ?string $estimated,
        ?string $actual,
        string $state,
        string $entryPoint,
        bool $planned,
        ?int $expenseId = null,
    ): array {
        return [
            'key' => $key,
            'source' => $source,
            'label' => $label,
            'basis' => $basis,
            'quantity' => $quantity,
            'shared' => $basis === 'per_departure',
            'planned' => $planned,
            'estimated_egp' => $estimated,
            'actual_egp' => $actual,
            'state' => $state,
            'resolved' => in_array($state, self::RESOLVED_STATES, true),
            // Signed on purpose: under budget is the usual case, and Egp
            // refuses negatives because a cost cannot be one.
            'variance_egp' => $actual === null || $estimated === null
                ? null
                : bcsub($actual, $estimated, Egp::SCALE),
            'entry_point' => $entryPoint,
            'expense_id' => $expenseId,
        ];
    }

    private function stateForAgreedFee(?string $agreed): string
    {
        if ($agreed === null) {
            return self::MISSING;
        }

        return bccomp($agreed, Egp::ZERO, Egp::SCALE) === 0 ? self::CONFIRMED_ZERO : self::INCURRED;
    }

    private function stateForExpense(?JourneyDepartureExpense $expense): string
    {
        if ($expense === null) {
            return self::MISSING;
        }

        return match ($expense->status) {
            ActualExpenseStatus::Pending => self::PENDING,
            ActualExpenseStatus::NotIncurred => self::NOT_INCURRED,
            ActualExpenseStatus::Incurred => bccomp(Egp::of($expense->amount_egp), Egp::ZERO, Egp::SCALE) === 0
                ? self::CONFIRMED_ZERO
                : self::INCURRED,
        };
    }

    // ── Reading the budget ───────────────────────────────────────────────

    /**
     * The budget this reconciliation is read against: the snapshot frozen at
     * completion wherever there is one, the live estimate until then.
     *
     * @return array{vehicle_cost_egp: string|null, lines: list<array<string, mixed>>}
     */
    private function budgetFor(JourneyDeparture $departure): array
    {
        $frozen = $departure->frozenEstimate();

        if ($frozen !== null) {
            return [
                'vehicle_cost_egp' => $frozen['vehicle_cost_egp'] ?? null,
                'lines' => array_values(array_filter($frozen['lines'] ?? [], 'is_array')),
            ];
        }

        $live = app(JourneyDepartureCosting::class)->estimateBreakdownFor($departure);

        return [
            'vehicle_cost_egp' => $live['vehicle_cost_egp'] ?? null,
            'lines' => $live['lines'] ?? [],
        ];
    }

    /**
     * The budget's lines folded to one per stable key.
     *
     * A per-booking or per-traveller expense is budgeted once per booking,
     * and those repetitions are one expense as far as entering its real cost
     * goes: the administrator pays for the permits once and enters one
     * figure. A per-departure expense is already counted once by the
     * estimate and stays that way.
     *
     * @param  array<string, mixed>  $budget
     * @return array<string, array<string, mixed>>
     */
    private function budgetedByKey(array $budget): array
    {
        $items = [];

        foreach ($budget['lines'] ?? [] as $line) {
            $key = $line['key'] ?? null;

            if (! is_string($key) || $key === '') {
                continue;
            }

            if (! isset($items[$key])) {
                $items[$key] = [
                    'key' => $key,
                    // The snapshot's own translations where it has them,
                    // and the string it stored where it does not. Never
                    // the journey's CURRENT name: a rename must not change
                    // what a historical line says it was for.
                    'label' => LocalizedText::pick(
                        $line['label_translations'] ?? null,
                        LocalizedText::pick($line['label'] ?? null, $key),
                    ) ?? $key,
                    'basis' => $line['basis'] ?? null,
                    'quantity' => 0,
                    'estimated_egp' => Egp::ZERO,
                ];
            }

            $items[$key]['quantity'] += (int) ($line['quantity'] ?? 1);
            $items[$key]['estimated_egp'] = Egp::add($items[$key]['estimated_egp'], $line['total_egp'] ?? null);
        }

        return $items;
    }

    /** @return array<string, JourneyDepartureExpense> */
    private function recordedByItemKey(JourneyDeparture $departure): array
    {
        $recorded = [];

        foreach ($departure->expenses as $expense) {
            if ($expense->item_key !== null) {
                $recorded[$expense->item_key] = $expense;
            }
        }

        return $recorded;
    }

    /** The stable key of the journey's guide service, if it has one. */
    private function guideServiceKey(JourneyDeparture $departure): ?string
    {
        $item = $this->extras->guideServiceItem($departure->journey);

        return $item === null ? null : (string) $item['key'];
    }
}
