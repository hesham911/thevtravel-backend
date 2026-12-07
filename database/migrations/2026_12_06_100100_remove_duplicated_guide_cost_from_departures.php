<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes the second record of the guide's cost, and says what the vehicle
 * cost column now means.
 *
 * The duplication
 * ---------------
 * After the driver and the guide moved onto the departure, the same money was
 * recorded twice in two currencies:
 *
 *   agreed_guide_fee_amount   the obligation, in USD, with its own payment
 *                             record (tour_guide_paid_amount) saying when the
 *                             company discharged it
 *   actual_guide_cost_egp     "guide actually paid", in EGP
 *
 * A profitability figure that subtracted both charged the guide twice. The
 * obligation and its settlement are the authoritative pair — one says what is
 * owed, the other says it was paid — so the EGP column goes.
 *
 * `actual_vehicle_cost_egp` was labelled "vehicle and driver actually paid",
 * which overlapped the agreed driver fee in exactly the same way. The column
 * stays, because hiring a van is a real cost in EGP, but it now means the
 * VEHICLE alone: the driver's pay is the agreed fee. The label is corrected
 * in the same change so the screen cannot keep inviting the old meaning.
 *
 * Data safety: refuses to drop a column that still holds a figure, so an
 * environment where somebody has recorded guide costs stops here instead of
 * losing them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('journey_departures', 'actual_guide_cost_egp')) {
            return;
        }

        $recorded = DB::table('journey_departures')->whereNotNull('actual_guide_cost_egp')->count();

        if ($recorded > 0) {
            throw new RuntimeException(
                "Refusing to drop actual_guide_cost_egp: $recorded departure(s) still record a guide cost in EGP. "
                .'Re-enter these as the departure\'s agreed guide fee and its payment record first, so the '
                .'obligation and its settlement are the single source. Nothing has been changed.'
            );
        }

        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropColumn('actual_guide_cost_egp');
        });
    }

    public function down(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->decimal('actual_guide_cost_egp', 10, 2)->nullable()->after('actual_vehicle_cost_egp');
        });
    }
};
