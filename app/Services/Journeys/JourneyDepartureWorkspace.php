<?php

namespace App\Services\Journeys;

use App\Actions\Journeys\AssignJourneyDriver;
use App\DTOs\Journeys\JourneyDepartureEconomics;
use App\Enums\Journeys\DriverVehicleFit;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\JourneyDepartureExpense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One departure's operational picture, assembled once per render.
 *
 * Why this exists
 * ---------------
 * The departure page asks the same three questions many times over. Its
 * economics section reads the costing service in eight separate entries, its
 * readiness badge asks the readiness service four times for one badge, and
 * the costing service itself assembles the whole reconciliation internally
 * to decide whether the realised cost is complete. Rendering one page meant
 * building the same estimate, the same expense list and the same readiness
 * answer a dozen times — no extra queries, because the relations are
 * eager-loaded, but a dozen passes over the journey's configuration with
 * bcmath and localisation on every line.
 *
 * So the page asks this instead, and this asks each service once.
 *
 * Not a cache
 * -----------
 * The memo lives for one request and is keyed by a fingerprint of everything
 * the three answers depend on: the departure's own operational and financial
 * columns, its expense rows, and the bookings on board. Any change an action
 * makes moves the fingerprint, so a re-render after an action computes
 * again — which is the behaviour that matters, because a stale financial
 * figure on the screen after a save is worse than a slow one.
 *
 * It holds no authority of its own. Every figure comes from the service that
 * owns it: JourneyDepartureCosting for the economics, the reconciliation for
 * the expense lines, the readiness service for the gaps. Nothing is
 * recomputed here and nothing is written.
 */
class JourneyDepartureWorkspace
{
    /** @var array<string, array<string, mixed>> */
    private static array $memo = [];

    public function __construct(
        private readonly JourneyDepartureCosting $costing,
        private readonly JourneyDepartureReconciliation $reconciliation,
        private readonly JourneyDepartureReadiness $readiness,
    ) {}

    public function economics(JourneyDeparture $departure): JourneyDepartureEconomics
    {
        return $this->remember($departure, 'economics', fn (): JourneyDepartureEconomics => $this->costing->for($departure));
    }

    /**
     * Every expense this departure incurs, estimated beside actual.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(JourneyDeparture $departure): array
    {
        return $this->remember($departure, 'lines', fn (): array => $this->reconciliation->lines($departure));
    }

    /** @return list<string> */
    public function gaps(JourneyDeparture $departure): array
    {
        return $this->remember($departure, 'gaps', fn (): array => $this->readiness->gaps($departure));
    }

    public function isReady(JourneyDeparture $departure): bool
    {
        return $this->gaps($departure) === [];
    }

    public function readinessApplies(JourneyDeparture $departure): bool
    {
        return $this->readiness->applies($departure);
    }

    public function isReconciliationComplete(JourneyDeparture $departure): bool
    {
        foreach ($this->lines($departure) as $line) {
            if (! JourneyDepartureReconciliation::isResolved($line)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The expense lines whose amount this departure's own cost sheet owns.
     *
     * The two agreed obligations are excluded: each is entered with the
     * agreement that created it and has its own row in the same form. A line
     * that appears in both places is the duplicate entry the architecture
     * exists to prevent.
     *
     * @return list<array<string, mixed>>
     */
    public function expenseLines(JourneyDeparture $departure): array
    {
        return array_values(array_filter(
            $this->lines($departure),
            fn (array $line): bool => $line['source'] === JourneyDepartureReconciliation::SOURCE_EXPENSE,
        ));
    }

    /**
     * The cost sheet as the unified form's rows: every applicable expense,
     * answered or not, with whatever has already been recorded against it.
     *
     * Assembled from the reconciliation rather than from the expenses table,
     * which is what makes the form present the applicable expenses instead
     * of asking the administrator to recreate the budget.
     *
     * @return list<array<string, mixed>>
     */
    public function costSheetRows(JourneyDeparture $departure): array
    {
        $rows = [];

        foreach ($this->expenseLines($departure) as $line) {
            if (! $line['planned'] && $line['expense_id'] === null) {
                continue;
            }

            if (! $line['planned']) {
                // An unplanned expense already recorded. It keeps its own
                // row here so its amount can be corrected, but it is not
                // part of the budget's list.
                $rows[] = $this->row($line, $departure, unplanned: true);

                continue;
            }

            $rows[] = $this->row($line, $departure, unplanned: false);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function row(array $line, JourneyDeparture $departure, bool $unplanned): array
    {
        $expense = $line['expense_id'] === null
            ? null
            : $departure->expenses->firstWhere('id', $line['expense_id']);

        return [
            // The opaque key, never a label. An unplanned row carries the
            // synthetic key the reconciliation gave it and writes against
            // no item at all.
            'key' => $unplanned ? null : $line['key'],
            'expense_id' => $line['expense_id'],
            'label' => $line['label'],
            'estimated_egp' => $line['estimated_egp'],
            'shared' => $line['shared'],
            'unplanned' => $unplanned,
            // Blank where nothing has been recorded, so an untouched row
            // writes nothing and the line stays visibly unanswered.
            'status' => $expense?->status->value ?? '',
            'amount_egp' => $expense?->amount_egp,
            'incurred_on' => $expense?->incurred_on?->toDateString() ?? $departure->departure_date?->toDateString(),
            'notes' => $expense?->notes,
        ];
    }

    /**
     * Other departures this departure's driver is already out on, on the same
     * day.
     *
     * Advisory, and drawn only from the operational records that actually say
     * where a driver is: journey departures on that date which have not been
     * cancelled. It is a warning and not a rule — a driver's own day is
     * theirs to arrange, and the office may know something this table does
     * not — so nothing is refused on the strength of it.
     */
    public function driverSameDayDepartures(JourneyDeparture $departure): int
    {
        return $this->remember($departure, 'driver_conflicts', function () use ($departure): int {
            if ($departure->driver_id === null || $departure->departure_date === null) {
                return 0;
            }

            return JourneyDeparture::query()
                ->where('driver_id', $departure->driver_id)
                ->whereKeyNot($departure->getKey())
                ->whereDate('departure_date', $departure->departure_date->toDateString())
                ->where('status', '!=', JourneyDepartureStatus::Cancelled->value)
                ->count();
        });
    }

    /**
     * Guides already out on another departure on this date, by guide id.
     *
     * @return array<int, int>
     */
    public function guideSameDayDepartures(JourneyDeparture $departure): array
    {
        return $this->remember($departure, 'guide_conflicts', function () use ($departure): array {
            if ($departure->departure_date === null) {
                return [];
            }

            return JourneyDeparture::query()
                ->whereNotNull('tour_guide_id')
                ->whereKeyNot($departure->getKey())
                ->whereDate('departure_date', $departure->departure_date->toDateString())
                ->where('status', '!=', JourneyDepartureStatus::Cancelled->value)
                ->selectRaw('tour_guide_id, count(*) as aggregate')
                ->groupBy('tour_guide_id')
                ->pluck('aggregate', 'tour_guide_id')
                ->map(fn (mixed $count): int => (int) $count)
                ->all();
        });
    }

    /**
     * The bookings that could still join this departure.
     *
     * Private bookings included. A private booking is an exclusive vehicle
     * and gets a departure of its own — which is an ordinary standalone
     * operation and the commonest case there is — so a list that offered
     * only Group bookings left no way to put one on a van at all. Putting a
     * private booking onto an occupied departure, or anybody onto a private
     * customer's, still needs the recorded authorization the assignment
     * action demands.
     *
     * @return Collection<int, JourneyBooking>
     */
    public function assignableBookings(JourneyDeparture $departure): Collection
    {
        return $this->remember($departure, 'assignable', function () use ($departure): Collection {
            $remaining = $departure->remainingCapacity();

            return JourneyBooking::query()
                ->with('children')
                ->where('journey_id', $departure->journey_id)
                ->whereDate('travel_date', $departure->departure_date->toDateString())
                ->whereNull('journey_departure_id')
                ->whereNotNull('booking_type')
                ->whereNotIn('status', [
                    JourneyBookingStatus::Cancelled->value,
                    JourneyBookingStatus::Completed->value,
                ])
                ->orderBy('reference')
                // Bounded by what the largest vehicle could still take, so a
                // busy date cannot load a page with bookings that could never
                // join this departure.
                ->get()
                ->filter(fn (JourneyBooking $booking): bool => $booking->total_travellers <= $remaining)
                ->values();
        });
    }

    /**
     * Whether a booking joining this departure needs an authorization note.
     *
     * Exclusivity in both directions: a private customer was sold a vehicle
     * to themselves, so sharing theirs — or putting them on somebody
     * else's — is a decision a person has to record a reason for. Asked here
     * so the form can ask for the reason before it submits; the assignment
     * action refuses without one regardless.
     */
    public function sharingNeedsAuthorization(JourneyDeparture $departure, JourneyBooking $booking): bool
    {
        $onBoard = $departure->eligibleBookings();

        if ($onBoard->isEmpty()) {
            return false;
        }

        return $booking->booking_type === JourneyBookingType::Private
            || $onBoard->contains(
                fn (JourneyBooking $other): bool => $other->booking_type === JourneyBookingType::Private
            );
    }

    /**
     * Drivers that may be put on this departure, with the vehicle each one
     * runs and whether they are already out that day.
     *
     * @return Collection<int, Driver>
     */
    public function assignableDrivers(JourneyDeparture $departure): Collection
    {
        return $this->remember($departure, 'drivers', function () use ($departure): Collection {
            $date = $departure->departure_date?->toDateString();

            return Driver::query()
                ->where(fn (Builder $query): Builder => $query
                    ->where('is_active', true)
                    ->orWhere('id', $departure->driver_id))
                ->withCount(['journeyDepartures as same_day_count' => fn (Builder $query) => $query
                    ->whereDate('departure_date', $date)
                    ->where('status', '!=', JourneyDepartureStatus::Cancelled->value)
                    ->whereKeyNot($departure->getKey())])
                ->orderBy('name')
                ->get();
        });
    }

    /**
     * How a driver's vehicle sits against the party on this departure.
     *
     * Returns null when there is nothing to judge — no driver chosen, or no
     * party on board yet — so the indicator stays off the screen rather than
     * saying something vacuous.
     *
     * This decides nothing. It is read by the form to show a note beside the
     * selector; no assignment rule consults it, and
     * {@see AssignJourneyDriver} is unchanged.
     */
    public function driverVehicleFit(JourneyDeparture $departure, ?Driver $driver): ?DriverVehicleFit
    {
        if ($driver === null) {
            return null;
        }

        $passengers = $departure->passengerCount();

        if ($passengers < 1) {
            return null;
        }

        $capacity = (int) $driver->passenger_capacity;

        // A capacity of zero or less is not a vehicle that seats nobody; it
        // is a record nobody filled in. Saying "insufficient" there would
        // report a data gap as an operational problem.
        if ($capacity < 1) {
            return DriverVehicleFit::Unknown;
        }

        if ($passengers > $capacity) {
            return DriverVehicleFit::InsufficientCapacity;
        }

        $needed = $departure->operationalVehicle();

        if ($needed === null) {
            return DriverVehicleFit::Unknown;
        }

        return $this->categoryForCapacity($capacity) === $needed
            ? DriverVehicleFit::Matches
            : DriverVehicleFit::LargerVehicle;
    }

    /**
     * The category whose band contains this capacity, by the same
     * config('journeys.vehicles') limits the rest of the domain uses.
     *
     * A capacity above every band — somebody recorded a coach — belongs to
     * no category here. That is not a failure: the party has already been
     * shown to fit, so the honest answer is "a different, roomier vehicle".
     */
    private function categoryForCapacity(int $capacity): ?VehicleCategory
    {
        foreach (VehicleCategory::cases() as $category) {
            if ($category->seats($capacity)) {
                return $category;
            }
        }

        return null;
    }

    /**
     * @template TValue
     *
     * @param  callable(): TValue  $compute
     * @return TValue
     */
    private function remember(JourneyDeparture $departure, string $slot, callable $compute): mixed
    {
        $key = $this->fingerprint($departure);

        if (! array_key_exists($slot, self::$memo[$key] ?? [])) {
            self::$memo[$key][$slot] = $compute();
        }

        /** @var TValue */
        return self::$memo[$key][$slot];
    }

    /**
     * Everything the three answers depend on, in one string.
     *
     * Deliberately long. A fingerprint that missed a column would hold a
     * figure on the screen that the records no longer support, and an
     * over-eager one only costs the work this class was written to avoid
     * doing twice.
     */
    private function fingerprint(JourneyDeparture $departure): string
    {
        $departure->loadMissing(['journey', 'bookings', 'bookings.children', 'expenses']);

        return implode('|', [
            $departure->getKey(),
            $departure->updated_at?->format('Y-m-d H:i:s.u') ?? '',
            $departure->status->value,
            $departure->vehicle_category?->value ?? '',
            $departure->driver_id ?? '',
            $departure->tour_guide_id ?? '',
            $departure->agreed_transportation_fee_egp ?? '',
            $departure->agreed_guide_fee_egp ?? '',
            $departure->transportation_fee_earned_egp ?? '',
            $departure->transportation_fee_paid_egp ?? '',
            $departure->tour_guide_paid_egp ?? '',
            $departure->reporting_egp_per_usd ?? '',
            $departure->bookings->count(),
            $departure->bookings->sum(fn (JourneyBooking $booking): int => (int) $booking->getKey()),
            $departure->bookings
                ->map(fn (JourneyBooking $booking): string => $booking->status->value)
                ->implode(','),
            $departure->expenses->count(),
            $departure->expenses->map(fn (JourneyDepartureExpense $expense): string => implode(':', [
                (string) $expense->getKey(),
                (string) $expense->item_key,
                $expense->status->value,
                (string) $expense->amount_egp,
            ]))->implode(','),
        ]);
    }

    /** Forgets everything remembered. For tests that measure the work. */
    public static function flush(): void
    {
        self::$memo = [];
    }
}
