<?php

namespace App\Actions\Journeys;

use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use App\Models\TourGuide;
use App\Support\Pricing\Egp;
use Illuminate\Support\Facades\DB;

/**
 * Saves one departure's operational costs — all of them — from one form.
 *
 * Why this exists
 * ---------------
 * What a morning cost was answerable only one expense at a time: a modal
 * per line, each with its own exchange rate box and its own submit. A
 * departure with five expenses was five open-edit-submit cycles, and the
 * administrator could not see the list they were working through while they
 * worked through it. The costs were right and the workflow was unusable,
 * which in practice meant the costs were not entered at all.
 *
 * What it is NOT
 * --------------
 * It is not a new place where money lives, and it is not a second
 * calculation of anything. Every amount keeps the one authoritative record
 * it already had, written by the action that already owned it:
 *
 *   the combined transportation fee  AssignJourneyDriver
 *                                    → journey_departures.agreed_transportation_fee_egp
 *   the guide's fee, where one applies
 *                                    AssignTourGuide
 *                                    → journey_departures.agreed_guide_fee_egp
 *   every other expense              RecordDepartureExpense
 *                                    → one journey_departure_expenses row
 *
 * This class adds exactly three things: one transaction, one pass over the
 * rows, and the refusal of a row the administrator may not write. It
 * contains no validation of its own that the domain actions do not already
 * perform, and it never writes to a model directly.
 *
 * Permissions are per operation, not per form
 * -------------------------------------------
 * A unified form must not become a single broad permission. Recording what
 * the day cost (`journey_departures.record_expenses`) and putting a driver
 * or a guide on the departure (`journey_departures.assign_driver`,
 * `journey_departures.assign_tour_guide`) stay three separate authorities,
 * each checked here before the block is read and checked again inside the
 * action that performs it. A submission carrying a block its author may not
 * perform is refused outright rather than partly applied: the fields are not
 * rendered for them, so a payload that contains one did not come from the
 * form.
 *
 * All or nothing
 * --------------
 * One transaction around the lot. A refusal anywhere — an amount typed
 * beside "not established yet", a fee on a departure that has since
 * completed, a duplicate expense line — rolls back everything in the
 * submission. A half-saved cost sheet reads as a complete one.
 *
 * Nothing is assumed from silence
 * -------------------------------
 * A row left unanswered writes no record at all, so the line stays in the
 * state `missing` and the departure's realised cost stays incomplete. This
 * is the whole point: an empty box is not a zero, and a cost sheet that
 * silently completed itself with zeroes would report a profit the operation
 * has not made.
 */
class SaveDepartureOperationalCosts
{
    /** The row status that means "leave this line as it is". */
    public const UNANSWERED = '';

    public function __construct(
        private readonly RecordDepartureExpense $recordExpense,
        private readonly AssignJourneyDriver $assignDriver,
        private readonly AssignTourGuide $assignGuide,
    ) {}

    /**
     * @param  array{
     *     egp_per_usd?: numeric-string|float|int|null,
     *     cost_notes?: string|null,
     *     transportation?: array<string, mixed>|null,
     *     guide?: array<string, mixed>|null,
     *     expenses?: array<array-key, array<string, mixed>>|null,
     *     additional?: array<array-key, array<string, mixed>>|null,
     * }  $data
     * @return array{expenses: int, agreements: int, unanswered: int}
     */
    public function handle(JourneyDeparture $departure, Admin $admin, array $data): array
    {
        $transportation = $this->block($data['transportation'] ?? null, 'driver_id');
        $guide = $this->block($data['guide'] ?? null, 'tour_guide_id');
        $expenseRows = $this->rows($data['expenses'] ?? null);
        $additionalRows = $this->rows($data['additional'] ?? null);

        // Before anything is read, let alone written. Each ability is also
        // re-checked by the action that performs the work; this refusal is
        // here so a crafted payload cannot reach a block whose fields were
        // never rendered for its author.
        if ($transportation !== null && ! $admin->can('assignDriver', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        if ($guide !== null && ! $admin->can('assignTourGuide', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        if (($expenseRows !== [] || $additionalRows !== []) && ! $admin->can('recordExpenses', $departure)) {
            throw JourneyDepartureException::unauthorized();
        }

        return DB::transaction(function () use (
            $departure,
            $admin,
            $data,
            $transportation,
            $guide,
            $expenseRows,
            $additionalRows,
        ): array {
            $agreements = 0;

            if ($transportation !== null && $this->transportationChanged($departure, $transportation)) {
                $this->assignDriver->handle(
                    $departure,
                    $admin,
                    Driver::query()->findOrFail($transportation['driver_id']),
                    [
                        'fee_amount' => $transportation['fee_amount'] ?? null,
                        'fee_notes' => $transportation['fee_notes'] ?? null,
                    ],
                );

                $agreements++;
            }

            if ($guide !== null && $this->guideChanged($departure, $guide)) {
                $this->assignGuide->handle(
                    $departure,
                    $admin,
                    TourGuide::query()->findOrFail($guide['tour_guide_id']),
                    [
                        'fee_amount' => $guide['fee_amount'] ?? null,
                        'agreement_notes' => $guide['agreement_notes'] ?? null,
                    ],
                );

                $agreements++;
            }

            $recorded = 0;
            $unanswered = 0;
            $notes = $data['cost_notes'] ?? null;
            $rate = $data['egp_per_usd'] ?? null;

            foreach ($expenseRows as $row) {
                $status = (string) ($row['status'] ?? self::UNANSWERED);

                if ($status === self::UNANSWERED) {
                    // No record, so the line stays `missing` and the
                    // departure's actual cost stays honestly incomplete.
                    $unanswered++;

                    continue;
                }

                $this->recordExpense->handle(
                    $departure->refresh(),
                    $admin,
                    [
                        'item_key' => $row['key'] ?? null,
                        'label' => $row['label'] ?? null,
                        'status' => $status,
                        'amount_egp' => $this->amountFor($status, $row),
                        'incurred_on' => $row['incurred_on'] ?? null,
                        'notes' => $row['notes'] ?? null,
                        'egp_per_usd' => $rate,
                        'cost_notes' => $notes,
                    ],
                    $this->existingExpense($departure, $row),
                );

                $notes = null;
                $recorded++;
            }

            foreach ($additionalRows as $row) {
                if (blank($row['label'] ?? null)) {
                    // An empty row the repeater added and nobody filled in.
                    continue;
                }

                $status = (string) ($row['status'] ?? self::UNANSWERED);

                $this->recordExpense->handle(
                    $departure->refresh(),
                    $admin,
                    [
                        // No item key: an unplanned expense is a real cost
                        // the budget did not foresee, and it belongs to this
                        // same sheet rather than a parallel one.
                        'item_key' => null,
                        'label' => $row['label'],
                        'status' => $status === self::UNANSWERED ? null : $status,
                        'amount_egp' => $this->amountFor($status, $row),
                        'incurred_on' => $row['incurred_on'] ?? null,
                        'notes' => $row['notes'] ?? null,
                        'egp_per_usd' => $rate,
                        'cost_notes' => $notes,
                    ],
                );

                $notes = null;
                $recorded++;
            }

            if ($agreements === 0 && $recorded === 0) {
                throw new JourneyDepartureException(__('admin.journey_departures.error_nothing_to_save'));
            }

            return ['expenses' => $recorded, 'agreements' => $agreements, 'unanswered' => $unanswered];
        });
    }

    /**
     * One optional block of the form, present only when its own identifying
     * field was filled in.
     *
     * @param  array<string, mixed>|null  $block
     * @return array<string, mixed>|null
     */
    private function block(?array $block, string $requiredKey): ?array
    {
        if ($block === null || blank($block[$requiredKey] ?? null)) {
            return null;
        }

        return $block;
    }

    /**
     * @param  array<array-key, array<string, mixed>>|null  $rows
     * @return list<array<string, mixed>>
     */
    private function rows(?array $rows): array
    {
        return array_values(array_filter($rows ?? [], 'is_array'));
    }

    /**
     * The amount, passed on only where the status carries one.
     *
     * A figure left in the box beside a status that takes none is dropped
     * here rather than sent on, because the repeater keeps the hidden input's
     * last value and RecordDepartureExpense refuses the pair — correctly, but
     * the administrator never typed it.
     *
     * @param  array<string, mixed>  $row
     */
    private function amountFor(string $status, array $row): ?string
    {
        if ($status !== 'incurred') {
            return null;
        }

        $amount = $row['amount_egp'] ?? null;

        return blank($amount) ? null : (string) $amount;
    }

    /**
     * The row already recording this item, so an edit corrects it rather
     * than colliding with the unique index on (departure, item key).
     *
     * @param  array<string, mixed>  $row
     */
    private function existingExpense(JourneyDeparture $departure, array $row): ?JourneyDepartureExpense
    {
        $itemKey = $row['key'] ?? null;

        if (blank($itemKey)) {
            return null;
        }

        return $departure->expenses->firstWhere('item_key', (string) $itemKey);
    }

    /**
     * Whether the transportation block actually changes the agreement.
     *
     * An unchanged block is not re-applied: re-running the assignment would
     * write an identical row and a second trail entry saying a decision was
     * made that nobody made.
     *
     * @param  array<string, mixed>  $block
     */
    private function transportationChanged(JourneyDeparture $departure, array $block): bool
    {
        return (int) $block['driver_id'] !== (int) $departure->driver_id
            || Egp::parse($block['fee_amount'] ?? null) !== $departure->agreed_transportation_fee_egp
            || ($block['fee_notes'] ?? null) !== $departure->transportation_fee_notes;
    }

    /** @param  array<string, mixed>  $block */
    private function guideChanged(JourneyDeparture $departure, array $block): bool
    {
        return (int) $block['tour_guide_id'] !== (int) $departure->tour_guide_id
            || Egp::parse($block['fee_amount'] ?? null) !== $departure->agreed_guide_fee_egp
            || ($block['agreement_notes'] ?? null) !== $departure->tour_guide_agreement_notes;
    }
}
