<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Corrects three things the previous batch got wrong about the real
 * business, now that the owner has confirmed how the operation actually
 * works.
 *
 * 1. One combined transportation obligation, not two
 * --------------------------------------------------
 * The company agrees with the driver on ONE fixed amount covering the
 * vehicle AND the driver's service — 8,500 EGP for the microbus and the man
 * driving it. There is no separate van rental and no separate wage. The
 * schema had both: `agreed_driver_fee_amount` for the driver and
 * `actual_vehicle_cost_egp` for the van, which meant either the same money
 * was recorded twice and subtracted twice from the margin, or an
 * administrator had to remember to type zero into one of them. Neither is a
 * financial record. `agreed_transportation_fee_egp` is now the single
 * authoritative figure and the vehicle column goes.
 *
 * 2. The provider agreements are in EGP
 * -------------------------------------
 * The customer pays in USD; the driver and the guide are owed in EGP. The
 * previous batch stored both fees in USD with a `currency` column defaulted
 * to USD, which forced an administrator to convert an 8,500 EGP agreement
 * into dollars by hand before entering it — making the stored figure a
 * derived number whose original is nowhere, and silently rewriting the
 * agreement every time the configured rate moves. The agreements are stored
 * as what they are, in pounds, with the `*_egp` suffix the rest of the cost
 * side already uses. Conversion to USD happens only for reporting, at a
 * rate recorded beside the figure.
 *
 * ONE rate per departure does the reporting, renamed from
 * `actual_egp_per_usd` to say what it is for. It is set the first time any
 * figure on the operation needs converting and is immutable thereafter, so
 * a later rate change can never rewrite a historical report. Two rate
 * columns — one for realised expenses and one for the provider obligations
 * — would let the same departure report at two rates and leave nothing able
 * to say which was right. The obligations themselves stay in pounds and
 * never change.
 *
 * 3. A payment record for the transportation fee
 * ----------------------------------------------
 * The guide's obligation had a payment record beside it; the driver's had
 * none, so "agreed" and "paid" were the same fact and nothing could say
 * whether the company had settled. The five columns here mirror the guide's
 * exactly, for the same reason: an obligation and its settlement are two
 * records, and a payment never recognises the expense a second time.
 *
 * 4. Customer collections are many per booking
 * --------------------------------------------
 * A customer may pay a deposit now and the balance later; the unique index
 * on `journey_booking_id` made that impossible and the action demanded the
 * exact full price. The index goes, `received_by` records whether the
 * company or a driver actually took the money (only a driver's receipt is a
 * company receivable against them), `driver_id` becomes nullable so a
 * deposit can be taken before any driver exists, and `idempotency_key`
 * carries the duplicate-submission protection the unique index used to
 * provide as a side effect — two concurrent submissions of one modal are
 * one payment, while two genuine equal instalments remain two.
 *
 * Data safety
 * -----------
 * A rename is not a conversion. The four fee columns renamed here were
 * stored in USD under a `currency` column that defaulted to USD, and their
 * new names say EGP: a stored 200 means 200 dollars before this migration
 * and 200 pounds after it, which is a silent eight-fold misstatement of what
 * the company owes. There is no correct automatic fix — the original
 * agreement was made in pounds and converted by hand at a rate nobody
 * recorded, so the pounds cannot be recovered from the dollars — so the
 * migration REFUSES rather than guessing, names the rows, and changes
 * nothing. It proceeds freely where no such figure was ever entered, which
 * is the actual state of this system: no commercial journey booking has been
 * taken and no provider agreement recorded.
 *
 * Renames preserve their data; the two drops refuse to run while the column
 * holds a figure, naming how many rows, and change nothing. There is no
 * sensible automatic way to split a recorded vehicle cost out of a combined
 * agreement that does not exist yet, so the migration stops rather than
 * guessing.
 */
return new class extends Migration
{
    /**
     * Old name => new name, on journey_departures. A rename keeps the data,
     * the index and the foreign key; MySQL 8 does it in place.
     *
     * @var array<string, string>
     */
    private const DEPARTURE_RENAMES = [
        'agreed_driver_fee_amount' => 'agreed_transportation_fee_egp',
        'driver_fee_notes' => 'transportation_fee_notes',
        'driver_fee_earned_amount' => 'transportation_fee_earned_egp',
        'agreed_guide_fee_amount' => 'agreed_guide_fee_egp',
        'tour_guide_paid_amount' => 'tour_guide_paid_egp',
        'actual_egp_per_usd' => 'reporting_egp_per_usd',
    ];

    public function up(): void
    {
        $this->assertNoCurrencyWouldBeReinterpreted();
        $this->assertNoCombinedTransportationDataWouldBeLost();

        foreach (self::DEPARTURE_RENAMES as $from => $to) {
            if (Schema::hasColumn('journey_departures', $from) && ! Schema::hasColumn('journey_departures', $to)) {
                Schema::table('journey_departures', function (Blueprint $table) use ($from, $to): void {
                    $table->renameColumn($from, $to);
                });
            }
        }

        Schema::table('journey_departures', function (Blueprint $table): void {
            if (Schema::hasColumn('journey_departures', 'actual_vehicle_cost_egp')) {
                // The combined transportation fee IS the vehicle cost. A
                // second column for it could only double-count.
                $table->dropColumn('actual_vehicle_cost_egp');
            }

            if (Schema::hasColumn('journey_departures', 'currency')) {
                // Nothing to record: each monetary column now says its own
                // currency in its name, which is the only way a figure in a
                // two-currency domain can be read safely.
                $table->dropColumn('currency');
            }
        });

        Schema::table('journey_departures', function (Blueprint $table): void {
            // ── The transportation fee's settlement ──────────────────────
            $table->decimal('transportation_fee_paid_egp', 10, 2)->nullable()
                ->after('transportation_fee_earned_egp');
            $table->timestamp('transportation_fee_paid_at')->nullable()
                ->after('transportation_fee_paid_egp');
            $table->string('transportation_fee_payment_reference')->nullable()
                ->after('transportation_fee_paid_at');
            $table->text('transportation_fee_payment_notes')->nullable()
                ->after('transportation_fee_payment_reference');
            // Named explicitly: the generated constraint name for this
            // table and column runs to the edge of MySQL's 64-character
            // identifier limit.
            $table->foreignId('transportation_fee_paid_by_admin_id')->nullable()
                ->after('transportation_fee_payment_notes');
            $table->foreign('transportation_fee_paid_by_admin_id', 'jd_transportation_payer_foreign')
                ->references('id')->on('admins')->nullOnDelete();

        });

        $this->correctCustomerCollections();
    }

    public function down(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropForeign('jd_transportation_payer_foreign');
        });

        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropColumn([
                'transportation_fee_paid_egp',
                'transportation_fee_paid_at',
                'transportation_fee_payment_reference',
                'transportation_fee_payment_notes',
                'transportation_fee_paid_by_admin_id',
            ]);
        });

        foreach (array_reverse(self::DEPARTURE_RENAMES, preserve_keys: true) as $from => $to) {
            Schema::table('journey_departures', function (Blueprint $table) use ($from, $to): void {
                $table->renameColumn($to, $from);
            });
        }

        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->char('currency', 3)->default('USD')->after('vehicle_category');
            $table->decimal('actual_vehicle_cost_egp', 10, 2)->nullable()->after('currency');
        });

        // Schema only, and it says so: the figures entered as a combined
        // transportation agreement are NOT split back into a vehicle cost
        // and a driver wage, because that split does not exist in the
        // business and inventing one would be a fabricated financial record.
        $this->revertCustomerCollections();
    }

    /**
     * Makes a booking's collections a series rather than a single row.
     *
     * Order matters and MySQL will say so: the foreign key on
     * `journey_booking_id` is using the unique index, and dropping an index
     * a constraint relies on fails with error 1553. So the plain index goes
     * on first, the constraint moves to it, and only then does the unique
     * one go.
     */
    private function correctCustomerCollections(): void
    {
        Schema::table('journey_customer_collections', function (Blueprint $table): void {
            $table->index('journey_booking_id', 'jcc_booking_index');
        });

        Schema::table('journey_customer_collections', function (Blueprint $table): void {
            $table->dropUnique('jcc_booking_unique');
        });

        Schema::table('journey_customer_collections', function (Blueprint $table): void {
            // Who actually took the money. Only a driver's receipt makes the
            // company's cash a receivable against that driver; a payment
            // into the office creates no driver debt at all, and defaulting
            // it the other way would invent one.
            $table->string('received_by', 16)->default('driver')->after('journey_booking_id');
            // A deposit can be taken over the phone weeks before anybody is
            // assigned to drive, so this is now nullable — but it is still
            // frozen at the moment of recording and never read through the
            // departure.
            $table->string('payment_reference')->nullable()->after('collected_at');
            // What stops one modal submitted twice from becoming two
            // payments, while leaving two genuine equal instalments as two.
            $table->string('idempotency_key', 64)->nullable()->after('payment_reference');
            $table->unique('idempotency_key', 'jcc_idempotency_unique');
        });

        Schema::table('journey_customer_collections', function (Blueprint $table): void {
            $table->unsignedBigInteger('driver_id')->nullable()->change();
        });
    }

    private function revertCustomerCollections(): void
    {
        Schema::table('journey_customer_collections', function (Blueprint $table): void {
            $table->dropUnique('jcc_idempotency_unique');
            $table->dropColumn(['received_by', 'payment_reference', 'idempotency_key']);
        });

        Schema::table('journey_customer_collections', function (Blueprint $table): void {
            $table->unique('journey_booking_id', 'jcc_booking_unique');
        });

        Schema::table('journey_customer_collections', function (Blueprint $table): void {
            $table->dropIndex('jcc_booking_index');
        });
    }

    /**
     * The monetary columns whose currency this migration redefines.
     *
     * Each was written in USD and each new name says EGP. The value is what
     * the column becomes, so a refusal can name both.
     *
     * @var array<string, string>
     */
    private const REINTERPRETED_AMOUNTS = [
        'agreed_driver_fee_amount' => 'agreed_transportation_fee_egp',
        'driver_fee_earned_amount' => 'transportation_fee_earned_egp',
        'agreed_guide_fee_amount' => 'agreed_guide_fee_egp',
        'tour_guide_paid_amount' => 'tour_guide_paid_egp',
    ];

    /**
     * Refuses to turn a dollar figure into a pound figure by renaming it.
     *
     * Checked BEFORE any DDL runs, against the live table rather than an
     * environment name, so the same migration is safe wherever it runs — and
     * so a refusal leaves the schema exactly as it was. MySQL does not roll
     * DDL back, which is the whole reason this runs first: a guard that fired
     * halfway through would leave a half-migrated table nobody could reason
     * about.
     *
     * A row whose recorded currency is already EGP is not reinterpreted and
     * does not count. Everything else does, including a row with no currency
     * recorded at all: the column defaulted to USD, and a figure whose
     * currency is unknown is not evidence that it is pounds.
     */
    private function assertNoCurrencyWouldBeReinterpreted(): void
    {
        $hasCurrency = Schema::hasColumn('journey_departures', 'currency');
        $conflicts = [];

        foreach (self::REINTERPRETED_AMOUNTS as $column => $becomes) {
            if (! Schema::hasColumn('journey_departures', $column)) {
                continue;
            }

            $query = DB::table('journey_departures')->whereNotNull($column);

            if ($hasCurrency) {
                $query->where(function ($where): void {
                    $where->whereNull('currency')->orWhere('currency', '!=', 'EGP');
                });
            }

            $count = $query->count();

            if ($count > 0) {
                $references = DB::table('journey_departures')
                    ->whereNotNull($column)
                    ->when($hasCurrency, fn ($query) => $query->where(function ($where): void {
                        $where->whereNull('currency')->orWhere('currency', '!=', 'EGP');
                    }))
                    ->orderBy('id')
                    ->limit(20)
                    ->pluck('reference')
                    ->all();

                $conflicts[] = "$column -> $becomes: $count row(s)"
                    .($references === [] ? '' : ' ('.implode(', ', $references).')');
            }
        }

        if ($conflicts === []) {
            return;
        }

        throw new RuntimeException(
            'Refusing to reinterpret recorded money as a different currency. These columns hold figures entered '
            ."in USD and this migration renames them to EGP:\n  ".implode("\n  ", $conflicts)
            ."\nA rename is not a conversion: a stored 200 would silently become 200 EGP. The original pound "
            .'agreement cannot be recovered from a dollar figure converted at a rate that was never recorded, so '
            .'nothing is converted here and nothing has been changed. Re-enter these agreements in the pounds they '
            .'were actually made in, against the new columns, before running this migration.'
        );
    }

    /**
     * Refuses to drop a column that still holds a figure.
     *
     * Checked against the live table rather than assumed from an environment
     * name, so the same migration is safe wherever it runs.
     */
    private function assertNoCombinedTransportationDataWouldBeLost(): void
    {
        if (! Schema::hasColumn('journey_departures', 'actual_vehicle_cost_egp')) {
            return;
        }

        $recorded = DB::table('journey_departures')->whereNotNull('actual_vehicle_cost_egp')->count();

        if ($recorded > 0) {
            throw new RuntimeException(
                "Refusing to drop actual_vehicle_cost_egp: $recorded departure(s) still record a separate vehicle "
                .'cost. The vehicle and the driver are one agreed EGP amount in this business, and there is no '
                .'correct way to fold a separate vehicle figure into an agreement that was never made as one. '
                .'Re-enter these as the departure\'s agreed transportation fee first. Nothing has been changed.'
            );
        }
    }
};
