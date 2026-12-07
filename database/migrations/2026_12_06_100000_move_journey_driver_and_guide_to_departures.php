<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the driver and the tour guide from the customer's booking to the
 * operational departure, and removes percentage driver compensation from the
 * journey domain.
 *
 * The defect this corrects
 * -----------------------
 * A departure is one real operation: one vehicle, one driver, one guide, and
 * one or more bookings travelling together. The driver and the guide were
 * owned by the BOOKING, so a departure carrying three bookings carried three
 * driver agreements and three guide obligations for one day's work. The
 * driver ledger summed the per-booking frozen amounts, so merging three
 * parties into one van paid the driver three times and recorded three guide
 * fees. No arithmetic could repair that, because the duplication was in the
 * ownership: the fee belongs to the operation, and the operation was not the
 * thing that held it.
 *
 * Percentage compensation goes with it. A fee for driving a van on a given
 * morning does not depend on how much the passengers happened to pay, and on
 * a merged departure there is no single booking revenue for a percentage to
 * be a percentage of. The journey domain now records one manually agreed
 * fixed fee per departure. The transportation module keeps its own
 * percentage commission, which is a different agreement about a different
 * kind of work and is deliberately left untouched.
 *
 * Currency
 * --------
 * The fees are USD, the one currency this business books in (Money::CURRENCY,
 * enforced on Journey). The settlement subsystem segregates a statement by
 * currency and converts nowhere, so a fee entered in any other currency
 * could not be added to a driver's balance at all. Operational costs stay in
 * EGP where they already are, and reach USD only through the rate recorded
 * on the departure.
 *
 * Data safety
 * -----------
 * Structural, not corrective: every operational fact being moved is written
 * only by the actions in App\Actions\Journeys, and there is no sensible
 * automatic answer to "which of these three driver agreements was the real
 * one". So this refuses to run rather than guess. If any booking still
 * carries a driver, a guide, an agreement or a payment, the migration stops
 * and names how many — nothing is dropped and the database is left exactly
 * as it was, for the data to be dealt with deliberately first.
 */
return new class extends Migration
{
    /**
     * Columns that move off the booking. Dropping them is the only
     * irreversible part of this migration, so it happens last and only after
     * the guard above has proved there is nothing in them.
     *
     * @var list<string>
     */
    private const MOVED_BOOKING_COLUMNS = [
        'driver_compensation_type',
        'driver_compensation_amount',
        'driver_compensation_percentage',
        'driver_compensation_earned_amount',
        'tour_guide_fee_amount',
        'tour_guide_agreement_notes',
        'tour_guide_paid_amount',
        'tour_guide_paid_at',
        'tour_guide_payment_reference',
        'tour_guide_payment_notes',
    ];

    public function up(): void
    {
        $this->assertNoOperationalDataWouldBeLost();

        Schema::table('journey_departures', function (Blueprint $table): void {
            // ── The operation's own currency ──────────────────────────────
            $table->char('currency', 3)->default('USD')->after('vehicle_category');

            // ── Driver ────────────────────────────────────────────────────
            // Who is expected to drive, and may still change.
            $table->foreignId('driver_id')->nullable()->after('currency')
                ->constrained('drivers')->nullOnDelete();
            // The fixed fee an administrator agreed for this departure. One
            // operation, one fee, however many bookings are on board. Never
            // derived from the journey's estimated costs and never from
            // booking revenue.
            $table->decimal('agreed_driver_fee_amount', 10, 2)->nullable()->after('driver_id');
            $table->text('driver_fee_notes')->nullable()->after('agreed_driver_fee_amount');
            // Frozen when the departure completes: the driver the settlement
            // owes, and what they earned. Reassigning afterwards cannot move
            // the earning to somebody who did not drive it. These names match
            // the transportation side so DriverPeriodLock's generic guard
            // reads both kinds of work the same way.
            $table->foreignId('completed_driver_id')->nullable()->after('driver_fee_notes')
                ->constrained('drivers')->nullOnDelete();
            $table->decimal('driver_fee_earned_amount', 10, 2)->nullable()->after('completed_driver_id');

            // ── Tour guide ────────────────────────────────────────────────
            $table->foreignId('tour_guide_id')->nullable()->after('driver_fee_earned_amount');
            $table->foreign('tour_guide_id', 'jd_tour_guide_foreign')
                ->references('id')->on('tour_guides')->nullOnDelete();
            // The lump sum agreed with the guide for the day, covering
            // everything they arrange. One departure, one obligation.
            $table->decimal('agreed_guide_fee_amount', 10, 2)->nullable()->after('tour_guide_id');
            $table->text('tour_guide_agreement_notes')->nullable()->after('agreed_guide_fee_amount');
            // The payment that discharges it — a separate record, so an
            // obligation and its settlement are never one figure.
            $table->decimal('tour_guide_paid_amount', 10, 2)->nullable()->after('tour_guide_agreement_notes');
            $table->timestamp('tour_guide_paid_at')->nullable()->after('tour_guide_paid_amount');
            $table->string('tour_guide_payment_reference')->nullable()->after('tour_guide_paid_at');
            $table->text('tour_guide_payment_notes')->nullable()->after('tour_guide_payment_reference');
            $table->foreignId('tour_guide_paid_by_admin_id')->nullable()->after('tour_guide_payment_notes')
                ->constrained('admins')->nullOnDelete();

            // ── Completion ────────────────────────────────────────────────
            // A departure had a completed status but no record of when or by
            // whom, which is what the settlement guard dates an earning by.
            $table->timestamp('completed_at')->nullable()->after('tour_guide_paid_by_admin_id');
            $table->foreignId('completed_by_admin_id')->nullable()->after('completed_at')
                ->constrained('admins')->nullOnDelete();

            $table->index(['driver_id', 'departure_date'], 'jd_driver_date_index');
            $table->index(['completed_driver_id', 'status'], 'jd_completed_driver_index');
            $table->index(['tour_guide_id', 'departure_date'], 'jd_guide_date_index');
        });

        // Order matters, and MySQL will say so: an index a foreign key relies
        // on cannot be dropped while the constraint exists (error 1553). The
        // constraints go first, then the indexes they were using, then the
        // columns.
        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->dropForeign(['driver_id']);
            $table->dropForeign(['completed_driver_id']);
            $table->dropForeign(['tour_guide_paid_by_admin_id']);
            $table->dropForeign('jb_tour_guide_foreign');
        });

        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->dropIndex(['driver_id', 'travel_date']);
            $table->dropIndex(['tour_guide_id', 'travel_date']);
        });

        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->dropColumn([
                'driver_id',
                'completed_driver_id',
                'tour_guide_id',
                'tour_guide_paid_by_admin_id',
                ...self::MOVED_BOOKING_COLUMNS,
            ]);
        });
    }

    /**
     * Restores the booking columns and removes the departure ones.
     *
     * Schema only, and it says so plainly: the rows that were on departures
     * are not pushed back onto bookings, because one departure fee cannot be
     * split across the bookings it covered without inventing a split. A
     * rollback is therefore a structural retreat to be followed by a
     * deliberate re-entry of the agreements, not a way to recover them.
     */
    public function down(): void
    {
        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->foreignId('driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->string('driver_compensation_type', 16)->nullable();
            $table->decimal('driver_compensation_amount', 10, 2)->nullable();
            $table->decimal('driver_compensation_percentage', 5, 2)->nullable();
            $table->foreignId('completed_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->decimal('driver_compensation_earned_amount', 10, 2)->nullable();

            $table->foreignId('tour_guide_id')->nullable();
            $table->foreign('tour_guide_id', 'jb_tour_guide_foreign')
                ->references('id')->on('tour_guides')->nullOnDelete();
            $table->decimal('tour_guide_fee_amount', 10, 2)->nullable();
            $table->text('tour_guide_agreement_notes')->nullable();
            $table->decimal('tour_guide_paid_amount', 10, 2)->nullable();
            $table->timestamp('tour_guide_paid_at')->nullable();
            $table->string('tour_guide_payment_reference')->nullable();
            $table->text('tour_guide_payment_notes')->nullable();
            $table->foreignId('tour_guide_paid_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();

            $table->index(['driver_id', 'travel_date']);
            $table->index(['tour_guide_id', 'travel_date']);
        });

        // Constraints, then the indexes they relied on, then the columns —
        // the same order up() needs, for the same reason (MySQL 1553).
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropForeign(['driver_id']);
            $table->dropForeign(['completed_driver_id']);
            $table->dropForeign(['tour_guide_paid_by_admin_id']);
            $table->dropForeign(['completed_by_admin_id']);
            $table->dropForeign('jd_tour_guide_foreign');
        });

        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropIndex('jd_driver_date_index');
            $table->dropIndex('jd_completed_driver_index');
            $table->dropIndex('jd_guide_date_index');
        });

        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropColumn([
                'currency', 'driver_id', 'completed_driver_id', 'tour_guide_id',
                'tour_guide_paid_by_admin_id', 'completed_by_admin_id',
                'agreed_driver_fee_amount', 'driver_fee_notes',
                'driver_fee_earned_amount', 'agreed_guide_fee_amount', 'tour_guide_agreement_notes',
                'tour_guide_paid_amount', 'tour_guide_paid_at', 'tour_guide_payment_reference',
                'tour_guide_payment_notes', 'completed_at',
            ]);
        });
    }

    /**
     * Refuses to drop a column that still holds an operational fact.
     *
     * Checked against the live table rather than assumed from an environment
     * name, so the same migration is safe wherever it runs.
     */
    private function assertNoOperationalDataWouldBeLost(): void
    {
        if (! Schema::hasColumn('journey_bookings', 'driver_id')) {
            return;
        }

        $occupied = DB::table('journey_bookings')
            ->whereNotNull('driver_id')
            ->orWhereNotNull('completed_driver_id')
            ->orWhereNotNull('driver_compensation_type')
            ->orWhereNotNull('driver_compensation_amount')
            ->orWhereNotNull('driver_compensation_percentage')
            ->orWhereNotNull('driver_compensation_earned_amount')
            ->orWhereNotNull('tour_guide_id')
            ->orWhereNotNull('tour_guide_fee_amount')
            ->orWhereNotNull('tour_guide_paid_at')
            ->count();

        if ($occupied > 0) {
            throw new RuntimeException(
                "Refusing to move driver and guide ownership: $occupied journey booking(s) still carry a driver, "
                .'a guide, an agreement or a payment. One departure fee cannot be derived from several booking '
                .'agreements without inventing one, so these must be settled or cleared deliberately first. '
                .'Nothing has been changed.'
            );
        }
    }
};
