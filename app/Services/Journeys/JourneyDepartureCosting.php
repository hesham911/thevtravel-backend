<?php

namespace App\Services\Journeys;

use App\DTOs\Journeys\JourneyDepartureEconomics;
use App\Enums\AgeBand;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Support\Localization\LocalizedText;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Illuminate\Support\Collection;

/**
 * What a departure costs and earns — the one place departure-level
 * profitability is calculated.
 *
 * It exists because a departure's cost is NOT the sum of its bookings'
 * costs. The vehicle, and every expense the owner configured as per
 * departure, are bought once for the van however many bookings are on it;
 * only the per-traveller and per-booking expenses scale. Anything that added
 * per-booking figures would over-count the largest lines and report a loss
 * on a perfectly profitable morning.
 *
 *   revenue = sum of each booking's own agreed price   (USD, read, never recomputed)
 *   budget  = one vehicle + per-departure expenses once
 *                         + per-booking expenses per booking
 *                         + per-traveller expenses by head
 *                         + each booking's own chosen extras            (EGP)
 *   actual  = one combined transportation fee + one guide fee
 *                         + the itemised expenses recorded on the ground (EGP)
 *
 * The two agreed fees are counted once each and are NOT also expenses. That
 * is the whole point of their living on the departure: a merged operation
 * pays one driver and one guide for one morning's work.
 *
 * Budget: live, then frozen
 * -------------------------
 * While a departure is being planned the budget follows the journey's
 * current configuration and the current rate, which is what a budget is for.
 * Once the operation has completed the budget is read from the snapshot
 * frozen at completion instead, so editing a cost, renaming an expense or
 * updating the exchange rate cannot retroactively rewrite what a morning
 * that has already happened was expected to cost.
 *
 * Nothing here writes anything. `snapshotFor()` returns the structure;
 * CompleteJourneyDeparture is what stores it.
 */
class JourneyDepartureCosting
{
    /**
     * This departure's economics as it stands.
     *
     * Cancelled bookings are excluded throughout — from the head count, from
     * the vehicle decision and from the revenue. The van is sized and costed
     * for the people actually coming.
     */
    public function for(JourneyDeparture $departure): JourneyDepartureEconomics
    {
        // bookings.children as well: a mandatory expense charged per child
        // needs each booking's age composition, and reading it lazily would
        // be one query per booking on an operations list. expenses because
        // the realised total is summed over them.
        $departure->loadMissing(['journey', 'bookings', 'bookings.children', 'expenses']);

        $bookings = $departure->eligibleBookings();
        $passengers = $departure->passengerCount();
        $vehicle = $departure->operationalVehicle();

        $revenue = Money::ZERO;
        $legacyPriced = 0;

        foreach ($bookings as $booking) {
            // The customer's own figure: the agreed price if one has been
            // agreed, the backend's original quote until then. Never
            // re-derived from the journey's current costs.
            $revenue = Money::add($revenue, $booking->payablePrice());

            if (! $booking->usesCostBasedPricing()) {
                $legacyPriced++;
            }
        }

        // The frozen budget wins wherever there is one. A completed
        // operation's expectation is a historical fact, and recomputing it
        // from today's configuration is what made the variance meaningless.
        $frozen = $departure->frozenEstimate();

        $live = $frozen !== null || $vehicle === null || $passengers < 1
            ? null
            : $this->estimateBreakdown($departure->journey, $vehicle, $passengers, $bookings);

        $estimatedEgp = $frozen !== null ? ($frozen['total_egp'] ?? null) : ($live['total_egp'] ?? null);

        // The budget is handed to the reconciliation rather than recomputed
        // by it: a completed operation reconciles against the snapshot
        // frozen at completion, and one being planned against today's
        // configuration.
        $budget = $frozen ?? $live;
        $reconciliation = app(JourneyDepartureReconciliation::class);
        $unresolved = $reconciliation->unresolved($departure, $budget === null ? ['lines' => []] : [
            'vehicle_cost_egp' => $budget['vehicle_cost_egp'] ?? null,
            'lines' => array_values(array_filter($budget['lines'] ?? [], 'is_array')),
        ]);

        // Complete means every applicable expense has been entered or
        // explicitly answered — so summing the recorded rows is the real
        // total, and a departure whose applicable expenses are all answered
        // with none recorded genuinely spent nothing on them. Incomplete
        // means the total is unknown, and unknown is never zero.
        $actualExpenses = $unresolved === []
            ? ($departure->actualExpensesEgp() ?? Egp::ZERO)
            : null;

        return new JourneyDepartureEconomics(
            passengerCount: $passengers,
            bookingCount: $bookings->count(),
            vehicle: $vehicle,
            vehicleCapacity: $vehicle?->maxCapacity(),
            revenueUsd: $revenue,
            estimatedCostEgp: $estimatedEgp,
            // Read, never derived: the fees an administrator agreed for this
            // operation, in the pounds they were agreed in, counted once
            // each however many bookings travel.
            agreedTransportationFeeEgp: $departure->agreed_transportation_fee_egp === null
                ? null
                : Egp::of($departure->agreed_transportation_fee_egp),
            agreedGuideFeeEgp: $departure->agreed_guide_fee_egp === null
                ? null
                : Egp::of($departure->agreed_guide_fee_egp),
            actualExpensesEgp: $actualExpenses,
            reportingEgpPerUsd: $departure->reportingRate(),
            legacyPricedBookingCount: $legacyPriced,
            warnings: $this->warnings($departure, $passengers, $unresolved),
            estimateIsFrozen: $frozen !== null,
            hasUnresolvedExpenses: $unresolved !== [],
            guideServiceApplies: $departure->requiresGuideService(),
            unresolvedExpenseLabels: array_values(array_map(
                fn (array $line): string => (string) $line['label'],
                $unresolved,
            )),
        );
    }

    /**
     * The budget, itemised, ready to be frozen onto a completing departure.
     *
     * Everything needed to reproduce the figure without consulting the
     * journey again: the vehicle and its cost, each expense line with its
     * stable item key, the label as it read today, the basis, the quantity
     * applied, and the rate used. A later rename, deletion or rate change
     * cannot reach any of it.
     *
     * Null when the budget cannot be worked out at all, in which case
     * nothing is frozen: an invented snapshot would be worse than none,
     * because it would look authoritative.
     *
     * @return array{
     *     frozen_at: string,
     *     egp_per_usd: string|null,
     *     vehicle_category: string|null,
     *     passenger_count: int,
     *     booking_count: int,
     *     vehicle_cost_egp: string,
     *     lines: list<array<string, mixed>>,
     *     total_egp: string,
     *     total_usd: string|null,
     *     expected_revenue_usd: string,
     *     expected_profit_usd: string|null,
     * }|null
     */
    public function snapshotFor(JourneyDeparture $departure): ?array
    {
        $departure->loadMissing(['journey', 'bookings', 'bookings.children']);

        $bookings = $departure->eligibleBookings();
        $passengers = $departure->passengerCount();
        $vehicle = $departure->operationalVehicle();

        if ($vehicle === null || $passengers < 1) {
            return null;
        }

        $breakdown = $this->estimateBreakdown($departure->journey, $vehicle, $passengers, $bookings);

        if ($breakdown === null) {
            return null;
        }

        $rate = $departure->reportingRate();
        $revenue = Money::add(...$bookings->map(
            fn (JourneyBooking $booking): string => $booking->payablePrice()
        )->all());

        $totalUsd = $rate === null ? null : Money::of(Egp::toUsd($breakdown['total_egp'], $rate));

        return [
            'frozen_at' => now()->toIso8601String(),
            'egp_per_usd' => $rate,
            'vehicle_category' => $vehicle->value,
            'passenger_count' => $passengers,
            'booking_count' => $bookings->count(),
            'vehicle_cost_egp' => $breakdown['vehicle_cost_egp'],
            'lines' => $breakdown['lines'],
            'total_egp' => $breakdown['total_egp'],
            'total_usd' => $totalUsd,
            'expected_revenue_usd' => $revenue,
            'expected_profit_usd' => $totalUsd === null ? null : Money::subtract($revenue, $totalUsd),
        ];
    }

    /**
     * What this departure would cost and earn if one more booking were put
     * on it — calculated BEFORE the merge, so an administrator sees the
     * vehicle upgrade and its effect on profit while they can still decide
     * against it.
     *
     * A hypothetical. Nothing is written and nothing is assigned.
     *
     * @return array{
     *     passengers_before: int,
     *     passengers_after: int,
     *     vehicle_before: VehicleCategory|null,
     *     vehicle_after: VehicleCategory|null,
     *     vehicle_changes: bool,
     *     profit_before: string|null,
     *     profit_after: string|null,
     *     cost_after_egp: string|null,
     *     revenue_after: string,
     *     loss_after: bool,
     * }
     */
    public function projectWith(JourneyDeparture $departure, JourneyBooking $booking): array
    {
        return $this->projectWithAll($departure, new Collection([$booking]));
    }

    /**
     * The same hypothetical for a SET of bookings, decided together.
     *
     * One projection for the whole selection rather than one per booking,
     * because the party the van has to seat — and therefore the vehicle and
     * the budget — is a property of the set. Projecting each booking against
     * the departure as it stands would show four separate four-traveller
     * merges and never the microbus the eight of them actually need.
     *
     * The single-booking case above is this with a set of one, so there is
     * one calculation and not two that could disagree.
     *
     * @param  Collection<int, JourneyBooking>  $bookings
     * @return array{
     *     passengers_before: int,
     *     passengers_after: int,
     *     vehicle_before: VehicleCategory|null,
     *     vehicle_after: VehicleCategory|null,
     *     vehicle_changes: bool,
     *     profit_before: string|null,
     *     profit_after: string|null,
     *     cost_after_egp: string|null,
     *     revenue_after: string,
     *     loss_after: bool,
     * }
     */
    public function projectWithAll(JourneyDeparture $departure, Collection $bookings): array
    {
        $current = $this->for($departure);

        $passengersAfter = $current->passengerCount + (int) $bookings->sum(
            fn (JourneyBooking $booking): int => $booking->total_travellers
        );
        $vehicleAfter = $passengersAfter <= VehicleCategory::Minibus->maxCapacity()
            ? VehicleCategory::forGroupSize($passengersAfter)
            : null;

        $revenueAfter = $bookings->reduce(
            fn (string $carry, JourneyBooking $booking): string => Money::add($carry, $booking->payablePrice()),
            $current->revenueUsd,
        );
        $rate = $departure->reportingRate();

        $costAfterEgp = $vehicleAfter === null
            ? null
            : $this->estimateCostEgp(
                $departure->journey,
                $vehicleAfter,
                $passengersAfter,
                $departure->eligibleBookings()->concat($bookings),
            );

        $costAfterUsd = $costAfterEgp === null || $rate === null
            ? null
            : Money::of(Egp::toUsd($costAfterEgp, $rate));

        return [
            'passengers_before' => $current->passengerCount,
            'passengers_after' => $passengersAfter,
            'vehicle_before' => $current->vehicle,
            'vehicle_after' => $vehicleAfter,
            'vehicle_changes' => $current->vehicle !== $vehicleAfter,
            'profit_before' => $current->estimatedProfitUsd(),
            'profit_after' => $costAfterUsd === null ? null : Money::subtract($revenueAfter, $costAfterUsd),
            'cost_after_egp' => $costAfterEgp,
            'revenue_after' => $revenueAfter,
            'loss_after' => $costAfterUsd !== null && Money::isNegative(Money::subtract($revenueAfter, $costAfterUsd)),
        ];
    }

    /**
     * This departure's budget, itemised, from its own party and vehicle.
     *
     * The live estimate, for callers that need the lines rather than the
     * total — the expense reconciliation reads it to know which expenses
     * apply. Null when the budget cannot be worked out at all.
     *
     * @return array{vehicle_cost_egp: string, lines: list<array<string, mixed>>, total_egp: string}|null
     */
    public function estimateBreakdownFor(JourneyDeparture $departure): ?array
    {
        $departure->loadMissing(['journey', 'bookings', 'bookings.children']);

        $vehicle = $departure->operationalVehicle();
        $passengers = $departure->passengerCount();

        if ($vehicle === null || $passengers < 1) {
            return null;
        }

        return $this->estimateBreakdown($departure->journey, $vehicle, $passengers, $departure->eligibleBookings());
    }

    /**
     * What this departure is budgeted to cost in EGP: one vehicle, plus
     * every configured operating expense on the basis the owner gave it.
     *
     * Null when it cannot be worked out. Never zero.
     */
    public function estimateCostEgp(Journey $journey, VehicleCategory $vehicle, int $passengers, ?Collection $bookings = null): ?string
    {
        return $this->estimateBreakdown($journey, $vehicle, $passengers, $bookings)['total_egp'] ?? null;
    }

    /**
     * The budget and the lines it is made of.
     *
     * A per-departure expense is counted once however many bookings share
     * the van; a per-booking expense once for each of them; a per-traveller
     * expense in proportion to the people actually travelling. That is the
     * whole arithmetic, and it is the reason a departure's cost is not the
     * sum of its bookings' costs.
     *
     * An estimate, from the journey's CURRENT configuration, because that is
     * what a budget is. The one thing read from history instead is each
     * booking's chosen extras, which are facts about that agreement rather
     * than a figure the operation is free to re-plan.
     *
     * @return array{vehicle_cost_egp: string, lines: list<array<string, mixed>>, total_egp: string}|null
     */
    private function estimateBreakdown(Journey $journey, VehicleCategory $vehicle, int $passengers, ?Collection $bookings = null): ?array
    {
        $vehicleCost = Egp::parse($journey->{$vehicle->costColumn()});

        if ($vehicleCost === null) {
            // Not zero: a departure costed at nothing shows a spectacular
            // profit, and an operator would act on it.
            return null;
        }

        $extras = app(JourneyExtras::class);

        if ($bookings === null) {
            // A head count is not enough once anything is configured: a
            // per-booking expense depends on how many bookings there are,
            // and a chosen extra on which booking chose it.
            return $extras->mandatoryItems($journey) === [] && $extras->optionalItems($journey) === []
                ? ['vehicle_cost_egp' => $vehicleCost, 'lines' => [], 'total_egp' => $vehicleCost]
                : null;
        }

        $total = $vehicleCost;
        $snapshotLines = [];

        // A per-departure expense is bought once for the van however many
        // bookings travel on it. That is the whole reason a departure has a
        // cost of its own, so it is counted by key and never twice.
        $departureCharged = [];

        foreach ($bookings as $booking) {
            try {
                $lines = $extras->mandatoryLines(
                    $journey,
                    $booking->total_travellers,
                    $this->adultsOf($booking),
                    $this->eligibleChildrenOf($booking),
                );
            } catch (JourneyBookingException) {
                return null;
            }

            foreach ($lines as $line) {
                if ($line['basis'] === 'per_departure') {
                    if (isset($departureCharged[$line['key']])) {
                        continue;
                    }

                    $departureCharged[$line['key']] = true;
                }

                $total = Egp::add($total, $line['total_egp']);
                $snapshotLines[] = $this->snapshotLine($line, $booking);
            }

            $chosen = $this->selectedOptionLines($booking, $journey, $extras);

            if ($chosen === null) {
                return null;
            }

            foreach ($chosen as $line) {
                $total = Egp::add($total, $line['total_egp']);
                $snapshotLines[] = $line;
            }
        }

        return ['vehicle_cost_egp' => $vehicleCost, 'lines' => $snapshotLines, 'total_egp' => $total];
    }

    /**
     * One budget line reduced to what a historical report needs.
     *
     * The stable key so the line can still be matched to its configured
     * item after a rename; the label as it reads today, because the item may
     * later be renamed or removed entirely and a report that says
     * "expense_7f3a" is not a report.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function snapshotLine(array $line, JourneyBooking $booking, bool $selectedOption = false): array
    {
        return [
            'key' => $line['key'] ?? null,
            'label' => $this->labelOf($line),
            // Every language the name was stored in AT THE MOMENT THIS WAS
            // SNAPSHOTTED, beside the single string older snapshots hold.
            //
            // The reconciliation screen is translated and the expense names
            // on it were not: `labelOf()` took the English one and nothing
            // else survived, so an Arabic operator read "Attraction
            // permits" and "Lunch" in an otherwise Arabic list, although
            // the journey had Arabic names for both.
            //
            // Captured rather than resolved later on purpose. A historical
            // line must keep the name it was agreed under, so this freezes
            // the translations as they were; reading today's configuration
            // instead would let a rename change what an old record says.
            // A snapshot taken before this exists has no translations, and
            // its stored string is shown exactly as it was written.
            'label_translations' => is_array($line['label'] ?? null)
                ? array_filter($line['label'], fn (mixed $value): bool => is_string($value) && filled($value))
                : [],
            'basis' => $line['basis'] ?? null,
            'quantity' => $line['quantity'] ?? 1,
            'unit_egp' => Egp::parse($line['cost_egp'] ?? null),
            'total_egp' => Egp::of($line['total_egp'] ?? null),
            'journey_booking_id' => $booking->getKey(),
            'selected_option' => $selectedOption || (bool) ($line['selected_option'] ?? false),
        ];
    }

    /**
     * The expense's name, in the language the panel is in.
     *
     * It used to take `label['en']` and nothing else, which is F8: the
     * reconciliation was fully translated except for the expense names, and
     * those were stored per language all along.
     *
     * @param  array<string, mixed>  $line
     */
    private function labelOf(array $line): string
    {
        return LocalizedText::pick($line['label'] ?? null)
            ?? (string) ($line['key'] ?? '');
    }

    /**
     * What this booking's chosen extras cost the operation, as lines.
     *
     * Read from the booking's OWN immutable snapshot wherever it has one.
     * An extra is a historical fact about an agreement: resolving it against
     * today's configuration means that renaming, disabling or deleting a
     * choice an old booking was sold changes — or destroys — the estimate for
     * a departure that has already been arranged. The snapshot records the
     * cost that was in force, itemised, and reading it is what makes a
     * configuration change safe.
     *
     * Null means the extras cannot be costed at all, which is distinct from
     * an empty list: a party priced by hand keeps only the keys it chose, and
     * a key whose definition has since gone has no cost anywhere.
     *
     * @return list<array<string, mixed>>|null
     */
    private function selectedOptionLines(JourneyBooking $booking, Journey $journey, JourneyExtras $extras): ?array
    {
        $snapshot = $booking->original_price_breakdown['cost_model']['costs_egp']['additional_expenses'] ?? null;

        if (is_array($snapshot)) {
            $lines = [];

            foreach ($snapshot as $line) {
                if (is_array($line) && ($line['selected_option'] ?? false)) {
                    $lines[] = $this->snapshotLine($line, $booking, selectedOption: true);
                }
            }

            return $lines;
        }

        $chosen = JourneyExtras::selectionKeys(
            $booking->original_price_breakdown['selected_options']
                ?? $booking->original_price_breakdown['selected_option']
                ?? null
        );

        if ($chosen === []) {
            return [];
        }

        $offered = array_column($extras->optionalItems($journey), null, 'key');
        $lines = [];

        foreach ($chosen as $key) {
            $option = $offered[$key] ?? null;
            $cost = $option === null ? null : Egp::parse($option['cost_egp'] ?? null);

            if ($cost === null) {
                return null;
            }

            $quantity = ($option['basis'] ?? null) === 'per_traveler' ? $booking->total_travellers : 1;

            $lines[] = $this->snapshotLine([
                ...$option,
                'quantity' => $quantity,
                'total_egp' => Egp::times($cost, $quantity),
            ], $booking, selectedOption: true);
        }

        return $lines;
    }

    /** Travellers on this booking charged as adults by the age policy. */
    private function adultsOf(JourneyBooking $booking): int
    {
        return $booking->adults_count
            + $booking->children->filter(fn ($child): bool => $child->age_band === AgeBand::Adult)->count();
    }

    /** Travellers on this booking charged as children aged 5 to 12. */
    private function eligibleChildrenOf(JourneyBooking $booking): int
    {
        return (int) ($booking->original_price_breakdown['category_counts']['children']
            ?? $booking->children->filter(fn ($child): bool => $child->age_band === AgeBand::Child)->count());
    }

    /**
     * What an operator needs told about this departure, in words. Warnings
     * describe; they never change a vehicle, a price or a status.
     *
     * @return list<string>
     */
    private function warnings(JourneyDeparture $departure, int $passengers, array $unresolved = []): array
    {
        $warnings = [];

        if ($departure->hasActualExpenses() && $departure->reportingRate() === null) {
            $warnings[] = __('admin.journey_departures.actual_fx_reconciliation');
        }

        if ($departure->isVehicleUndersized()) {
            $warnings[] = __('admin.journey_departures.vehicle_undersized_warning', [
                'capacity' => (int) $departure->vehicle_category?->maxCapacity(),
                'passengers' => $passengers,
            ]);
        }

        // An operation with expenses recorded but a fee nobody agreed cannot
        // have its profit worked out, and the operator is the only one who
        // can close the gap.
        if ($departure->hasActualExpenses() && $departure->hasUnagreedFees()) {
            $warnings[] = __('admin.journey_departures.unagreed_obligations_warning');
        }

        // An expense nobody has established is why the realised total is
        // blank, and saying so is the difference between a screen an
        // operator can act on and one that looks broken.
        // Named, not counted: "3 expenses are unresolved" sends somebody
        // hunting, while the names tell them what to go and find out.
        if ($unresolved !== []) {
            $warnings[] = __('admin.journey_departures.unresolved_expenses_warning', [
                // Locale-aware separator: Arabic writes its own comma.
                'expenses' => LocalizedText::list(array_map(
                    fn (array $line): string => (string) $line['label'],
                    $unresolved,
                )),
            ]);
        }

        if ($departure->needsReview() && filled($departure->review_reason)) {
            $warnings[] = (string) $departure->review_reason;
        }

        return $warnings;
    }
}
