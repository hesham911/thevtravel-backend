<?php

namespace App\Console\Commands\Journeys;

use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Transportation\CashHandoverEntryType;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Models\JourneyCustomerCollection;
use App\Models\JourneyDeparture;
use App\Models\JourneyReview;
use App\Models\JourneyReviewPhoto;
use App\Models\TransportationBooking;
use App\Models\TransportationCollectionRefund;
use App\Models\TransportationCustomerCollection;
use App\Services\Transportation\DriverLedger;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Removes the journey bookings created while the module was being verified,
 * and everything that hangs off them.
 *
 * Why this exists
 * ---------------
 * Verifying the journey booking module end to end meant creating real
 * records: bookings, reviews, photographs on disk, a guide payment, cash
 * collections and driver handovers. They are indistinguishable from real
 * work to every screen in the dashboard, which is the point — and the
 * reason they should not simply be left lying in a database somebody later
 * trusts.
 *
 * What makes a record "demo"
 * --------------------------
 * Nothing about being a journey booking. A booking is removed ONLY when it
 * identifies itself, by one of two explicit marks:
 *
 *   - its `admin_notes` begin with the tag (default "[verification-data]"),
 *     which the verification scripts wrote;
 *   - its reference was named on the command line with --reference.
 *
 * Everything else is listed and left exactly as it is. There is no "delete
 * all journey bookings", no date range and no "created by this admin" rule,
 * because every one of those would eventually take somebody's real booking.
 *
 * What it refuses to do
 * ---------------------
 * It never deletes a driver, a tour guide or a journey: those are roster and
 * catalogue records which may predate the verification run, and an empty
 * roster row is harmless while a deleted one is not.
 *
 * It never deletes a cash handover, settlement entry or monthly statement
 * belonging to a driver who has ANY other activity — transportation
 * bookings, transportation collections or refunds, or journey bookings that
 * are not demo. A handover is cash the driver handed over, not cash from one
 * booking: where it could cover real work as well as demo work, the command
 * flags it and stops rather than guessing which part was which.
 *
 * It never leaves a balance that cannot be true. After planning the deletes
 * it recomputes each affected driver's two balances from what would remain,
 * and aborts if either would come out negative — which is what a handover
 * left behind without the collection it settled would produce.
 *
 * Safety
 * ------
 *   - local environment only;
 *   - --confirm-database must name the database the connection is actually
 *     pointed at, so a misconfigured .env cannot send this at the wrong one;
 *   - a dry run by default. --execute is required to write anything, and
 *     everything happens in one transaction.
 *
 * Rollback
 * --------
 * There is none. These are hard deletes, and the photographs are removed
 * from disk with their media rows: a soft delete would leave exactly the
 * half-present records this command exists to avoid. Take a database dump
 * and copy storage/app/private before running it with --execute.
 *
 * Deliberately NOT wired into any deploy, seeder or migration.
 */
class PurgeJourneyDemoDataCommand extends Command
{
    protected $signature = 'journeys:purge-demo-data
        {--execute : Actually delete. Without this the command only reports}
        {--confirm-database= : The database name this is meant to run against}
        {--tag=[verification-data] : The admin_notes prefix that marks a demo booking}
        {--reference=* : Additional booking references to treat as demo}';

    protected $description = 'Remove the journey bookings created during verification, and their dependent records';

    /** Drivers whose shared ledger rows cannot be attributed to demo work alone. */
    private array $flagged = [];

    public function handle(DriverLedger $ledger): int
    {
        if (! $this->guardEnvironment()) {
            return self::FAILURE;
        }

        $bookings = $this->demoBookings();
        $this->reportClassification($bookings);

        if ($bookings->isEmpty()) {
            $this->info('No demo bookings matched. Nothing to do.');

            return self::SUCCESS;
        }

        $plan = $this->plan($bookings);
        $this->reportPlan($plan);

        if (! $this->reportBalances($plan, $ledger)) {
            return self::FAILURE;
        }

        if ($this->flagged !== []) {
            $this->newLine();
            $this->error('Stopping: shared financial records need a human decision (listed above).');

            return self::FAILURE;
        }

        if (! $this->option('execute')) {
            $this->newLine();
            $this->info('Dry run. Nothing was deleted. Re-run with --execute to apply.');

            return self::SUCCESS;
        }

        $this->purge($plan);

        $this->newLine();
        $this->info('Done. Re-run without --execute to confirm nothing matches any more.');

        return self::SUCCESS;
    }

    // ── Safety ──────────────────────────────────────────────────────────

    private function guardEnvironment(): bool
    {
        // `testing` is here so this command's own tests can exercise it
        // against the isolated test database. Every other environment —
        // staging and production above all — is refused outright.
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Refusing to run outside the local environment (APP_ENV='.app()->environment().').');

            return false;
        }

        $database = (string) DB::connection()->getDatabaseName();
        $confirmed = (string) $this->option('confirm-database');

        if ($confirmed === '') {
            $this->error('Name the database with --confirm-database='.$database.' to continue.');

            return false;
        }

        if ($confirmed !== $database) {
            $this->error("The connection is pointed at [{$database}], not [{$confirmed}]. Nothing was touched.");

            return false;
        }

        // A belt-and-braces check on the name itself: a local database that
        // calls itself production is more likely a misconfiguration than a
        // deliberate choice.
        if (preg_match('/prod|live/i', $database) === 1) {
            $this->error("The database name [{$database}] looks like a production database. Refusing.");

            return false;
        }

        $this->line("Database: {$database} (local)");

        return true;
    }

    // ── Classification ──────────────────────────────────────────────────

    /** @return Collection<int, JourneyBooking> */
    private function demoBookings(): Collection
    {
        $tag = (string) $this->option('tag');
        $references = array_filter((array) $this->option('reference'));

        return JourneyBooking::withTrashed()
            ->with(['review.photos', 'customerCollections', 'children', 'media'])
            ->where(function ($query) use ($tag, $references): void {
                $query->where('admin_notes', 'like', $this->escapeLike($tag).'%');

                if ($references !== []) {
                    $query->orWhereIn('reference', $references);
                }
            })
            ->orderBy('id')
            ->get();
    }

    /** @param  Collection<int, JourneyBooking>  $bookings */
    private function reportClassification(Collection $bookings): void
    {
        $total = JourneyBooking::withTrashed()->count();
        $kept = JourneyBooking::withTrashed()->whereNotIn('id', $bookings->modelKeys())->orderBy('id')->get();

        $this->newLine();
        $this->line("Journey bookings in this database: {$total}");
        $this->line('  marked as demo:  '.$bookings->count().' → '.($bookings->pluck('reference')->implode(', ') ?: '—'));
        $this->line('  left untouched:  '.$kept->count().' → '.($kept->pluck('reference')->implode(', ') ?: '—'));

        if ($kept->isNotEmpty()) {
            $this->comment('  (anything not carrying the tag or named with --reference is treated as real work)');
        }
    }

    // ── Planning ────────────────────────────────────────────────────────

    /**
     * Everything that would be deleted, gathered before anything is.
     *
     * @param  Collection<int, JourneyBooking>  $bookings
     * @return array<string, mixed>
     */
    private function plan(Collection $bookings): array
    {
        $bookingIds = $bookings->modelKeys();

        $reviews = JourneyReview::whereIn('journey_booking_id', $bookingIds)->get();
        $reviewPhotos = JourneyReviewPhoto::whereIn('journey_review_id', $reviews->modelKeys())->get();
        $collections = JourneyCustomerCollection::whereIn('journey_booking_id', $bookingIds)->get();
        $children = JourneyBookingChild::whereIn('journey_booking_id', $bookingIds)->get();
        $media = Media::query()
            ->where('model_type', (new JourneyBooking)->getMorphClass())
            ->whereIn('model_id', $bookingIds)
            ->get();

        // The operations these bookings travelled on. The driver, the guide
        // and their fees live here now, so a purge that ignored departures
        // would leave the earnings behind and the ledger would not balance.
        //
        // A departure is only listed when EVERY booking on it is demo data:
        // one real customer on the same van makes it a real operation, and
        // the demo booking is simply detached from it.
        $departureIds = $bookings->pluck('journey_departure_id')->filter()->unique()->values();
        $departures = JourneyDeparture::query()
            ->whereIn('id', $departureIds)
            ->withCount(['bookings as foreign_bookings_count' => fn ($query) => $query
                ->whereNotIn('id', $bookingIds)])
            ->get()
            ->filter(fn (JourneyDeparture $departure): bool => $departure->foreign_bookings_count === 0)
            ->values();

        // Every driver the demo records name, and whether the rest of their
        // ledger belongs to this verification run or to real work.
        $driverIds = $departures->pluck('driver_id')
            ->merge($departures->pluck('completed_driver_id'))
            ->merge($collections->pluck('driver_id'))
            ->filter()
            ->unique()
            ->values();

        $handovers = new Collection;
        $settlements = new Collection;
        $statements = new Collection;

        foreach ($driverIds as $driverId) {
            $driver = Driver::withTrashed()->find($driverId);

            if ($driver === null) {
                continue;
            }

            $driverHandovers = DriverCashHandover::where('driver_id', $driverId)->get();
            $driverSettlements = DriverSettlementEntry::where('driver_id', $driverId)->get();
            $driverStatements = DriverMonthlyStatement::where('driver_id', $driverId)->get();
            $otherWork = $this->nonDemoActivity($driverId, $bookingIds);

            if ($otherWork !== [] && ($driverHandovers->isNotEmpty() || $driverSettlements->isNotEmpty())) {
                // A handover is cash, not a booking: where the driver also
                // did real work it cannot be split, so a person decides.
                $this->flagged[] = [
                    'driver' => $driver,
                    'reason' => 'has non-demo activity ('.implode(', ', $otherWork).') and '
                        .$driverHandovers->count().' handover(s), '.$driverSettlements->count().' settlement entry(ies)',
                ];

                continue;
            }

            if ($otherWork !== []) {
                // Real work but no shared ledger rows: nothing of theirs is
                // deleted, and their demo bookings go on their own.
                continue;
            }

            $closed = $driverStatements->filter(fn (DriverMonthlyStatement $statement): bool => $statement->isClosed());

            if ($closed->isNotEmpty()) {
                $this->flagged[] = [
                    'driver' => $driver,
                    'reason' => 'has '.$closed->count().' CLOSED monthly statement(s); closing a period is an administrative act',
                ];

                continue;
            }

            $handovers = $handovers->merge($driverHandovers);
            $settlements = $settlements->merge($driverSettlements);
            $statements = $statements->merge($driverStatements);
        }

        return [
            'bookings' => $bookings,
            'departures' => $departures,
            'reviews' => $reviews,
            'reviewPhotos' => $reviewPhotos,
            'collections' => $collections,
            'children' => $children,
            'media' => $media,
            'handovers' => $handovers,
            'settlements' => $settlements,
            'statements' => $statements,
            'driverIds' => $driverIds,
        ];
    }

    /**
     * What this driver has done that is not part of the demo set. Empty
     * means every record naming them is going away with this command.
     *
     * @param  array<int, int>  $demoBookingIds
     * @return list<string>
     */
    private function nonDemoActivity(int $driverId, array $demoBookingIds): array
    {
        $found = [];

        $transportBookings = TransportationBooking::withTrashed()
            ->where(fn ($query) => $query->where('driver_id', $driverId)->orWhere('completed_driver_id', $driverId))
            ->count();

        if ($transportBookings > 0) {
            $found[] = "{$transportBookings} transportation booking(s)";
        }

        $transportCollections = TransportationCustomerCollection::where('driver_id', $driverId)->count();

        if ($transportCollections > 0) {
            $found[] = "{$transportCollections} transportation collection(s)";
        }

        $refunds = TransportationCollectionRefund::where('driver_id', $driverId)->count();

        if ($refunds > 0) {
            $found[] = "{$refunds} collection refund(s)";
        }

        $otherJourneys = JourneyDeparture::query()
            ->where(fn ($query) => $query->where('driver_id', $driverId)->orWhere('completed_driver_id', $driverId))
            ->whereDoesntHave('bookings', fn ($query) => $query->whereIn('id', $demoBookingIds))
            ->count();

        if ($otherJourneys > 0) {
            $found[] = "{$otherJourneys} non-demo journey departure(s)";
        }

        $otherCollections = JourneyCustomerCollection::where('driver_id', $driverId)
            ->whereNotIn('journey_booking_id', $demoBookingIds)
            ->count();

        if ($otherCollections > 0) {
            $found[] = "{$otherCollections} non-demo journey collection(s)";
        }

        return $found;
    }

    /** @param  array<string, mixed>  $plan */
    private function reportPlan(array $plan): void
    {
        $this->newLine();
        $this->line('Would delete:');

        foreach ([
            'journey bookings' => $plan['bookings'],
            '  their children rows' => $plan['children'],
            '  their reviews' => $plan['reviews'],
            '  their review photo links' => $plan['reviewPhotos'],
            '  their booking photos (media rows + files on disk)' => $plan['media'],
            '  their customer cash collections' => $plan['collections'],
            '  their departures (only where every booking is demo data)' => $plan['departures'],
            'driver cash handovers (demo-only drivers)' => $plan['handovers'],
            'driver settlement entries (demo-only drivers)' => $plan['settlements'],
            'driver monthly statements (demo-only drivers)' => $plan['statements'],
        ] as $label => $rows) {
            $this->line(sprintf('  %-52s %d', $label, $rows->count()));
        }

        $this->newLine();
        $this->line('Would NOT delete (left in place on purpose):');
        $this->line('  drivers, tour guides and journeys — roster and catalogue rows');
        $this->line('  guide payments — they are columns on the booking and go with it');

        if ($this->flagged !== []) {
            $this->newLine();
            $this->warn('FLAGGED FOR MANUAL REVIEW:');

            foreach ($this->flagged as $flag) {
                $this->warn("  driver {$flag['driver']->getKey()} ({$flag['driver']->name}): {$flag['reason']}");
            }
        }
    }

    // ── Balance safety ──────────────────────────────────────────────────

    /**
     * What each affected driver's balances would become, computed from what
     * would remain rather than from what is being removed.
     *
     * A negative balance afterwards means the plan is inconsistent — cash
     * handed over with no collection left to explain it, or a commission
     * payment with nothing earned behind it — and nothing is deleted.
     *
     * @param  array<string, mixed>  $plan
     */
    private function reportBalances(array $plan, DriverLedger $ledger): bool
    {
        if ($plan['driverIds']->isEmpty()) {
            return true;
        }

        $this->newLine();
        $this->line('Driver balances:');

        $removedCollections = $plan['collections']->groupBy('driver_id');
        $removedHandovers = $plan['handovers']->groupBy('driver_id');
        $removedEarnings = $plan['departures']->groupBy('completed_driver_id');
        $consistent = true;

        foreach ($plan['driverIds'] as $driverId) {
            $driver = Driver::withTrashed()->find($driverId);

            if ($driver === null) {
                continue;
            }

            $before = $ledger->balances($driver);

            $handoversGoing = $removedHandovers->get($driverId) ?? new Collection;

            // Only the payments this driver actually took are in their
            // receivable. A payment the office received is recorded against
            // the booking with no driver custody at all, so removing one
            // changes no driver's balance and subtracting it here would
            // under-state what is left.
            $collectionsGoing = ($removedCollections->get($driverId) ?? new Collection)
                ->filter(fn ($collection): bool => $collection->received_by === CollectionRecipient::Driver);

            $receivableAfter = Money::subtract(
                $before->companyReceivable,
                Money::of($collectionsGoing->sum('amount')),
            );
            // A handover that goes away gives back what it had taken off,
            // and a reversal that goes away takes back what it had given:
            // both rows are in the ledger's netHandoversTotal, so both have
            // to come out of this estimate or it will not match what the
            // ledger says afterwards.
            $receivableAfter = Money::add(
                $receivableAfter,
                Money::of($handoversGoing->where('entry_type', CashHandoverEntryType::Handover)->sum('amount_usd')),
            );
            $receivableAfter = Money::subtract(
                $receivableAfter,
                Money::of($handoversGoing->where('entry_type', CashHandoverEntryType::Reversal)->sum('amount_usd')),
            );
            // The USD payable is transfer commission only and is untouched
            // by removing journeys: a journey's transportation fee is an EGP
            // obligation in its own right. Subtracting pounds from dollars
            // here would have produced a figure that is neither.
            $payableAfter = $before->driverPayable;

            $journeyPayableAfter = bcsub(
                $before->journeyTransportationPayableEgp,
                Egp::of($removedEarnings->get($driverId)?->sum('transportation_fee_earned_egp')),
                Egp::SCALE,
            );

            $this->line(sprintf(
                '  driver %-4d %-28s receivable %10s → %-10s   payable %8s → %-8s   journey fees %10s → %s EGP',
                $driver->getKey(),
                Str::limit($driver->name, 26),
                $before->companyReceivable,
                $receivableAfter,
                $before->driverPayable,
                $payableAfter,
                $before->journeyTransportationPayableEgp,
                $journeyPayableAfter,
            ));

            if (Money::isNegative($receivableAfter)
                || Money::isNegative($payableAfter)
                || bccomp($journeyPayableAfter, Egp::ZERO, Egp::SCALE) < 0) {
                $consistent = false;
                $this->error("    a balance would go negative — the plan would leave this driver's ledger inconsistent");
            }
        }

        if (! $consistent) {
            $this->newLine();
            $this->error('Aborting: nothing was deleted.');
        }

        return $consistent;
    }

    // ── Deletion ────────────────────────────────────────────────────────

    /**
     * In foreign-key order, inside one transaction. Media goes through the
     * library rather than the query builder so the files leave the disk with
     * their rows; everything else is a hard delete, because a soft-deleted
     * financial row is exactly the half-present record this is clearing up.
     *
     * @param  array<string, mixed>  $plan
     */
    private function purge(array $plan): void
    {
        $this->newLine();
        $this->warn('Deleting…');

        DB::transaction(function () use ($plan): void {
            JourneyReviewPhoto::whereIn('id', $plan['reviewPhotos']->modelKeys())->delete();
            JourneyReview::whereIn('id', $plan['reviews']->modelKeys())->delete();
            JourneyCustomerCollection::whereIn('id', $plan['collections']->modelKeys())->delete();

            foreach ($plan['media'] as $media) {
                $media->delete();
            }

            JourneyBookingChild::whereIn('id', $plan['children']->modelKeys())->delete();
            JourneyBooking::withTrashed()->whereIn('id', $plan['bookings']->modelKeys())->forceDelete();

            // After the bookings, so the foreign key is already clear, and
            // only the departures nothing real was travelling on.
            JourneyDeparture::whereIn('id', $plan['departures']->modelKeys())->delete();

            DriverCashHandover::whereIn('id', $plan['handovers']->modelKeys())->delete();
            DriverSettlementEntry::whereIn('id', $plan['settlements']->modelKeys())->delete();
            DriverMonthlyStatement::whereIn('id', $plan['statements']->modelKeys())->delete();
        });

        $this->info('Deleted.');
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }
}
