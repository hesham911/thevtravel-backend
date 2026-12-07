<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stops a hard deletion from orphaning a historical earning.
 *
 * `completed_driver_id` and `transportation_fee_earned_egp` are frozen
 * together when a departure completes: they say who drove that morning and
 * what they earned for it, and the driver's settlement is built from them.
 * The foreign key was `nullOnDelete`, so force-deleting a driver left the
 * earning behind with nobody to pay it to — a row asserting that 8,500 EGP
 * is owed, with no answer to whom. The money does not stop being owed
 * because a record was removed.
 *
 * `tour_guide_id` is the same thing on the guide's side: the agreed fee
 * stays on the departure and the guide it was agreed with would be gone.
 *
 * Both now RESTRICT. Drivers and guides are soft-deleted in normal use —
 * which is what keeps a historical operation readable and is unaffected by
 * this — so the only thing refused is the hard deletion of somebody the
 * company's own records say it owes money to, or paid.
 *
 * `driver_id` is deliberately left as it was: it names who is EXPECTED to
 * drive, carries no earning, and nulling it on an upcoming departure loses
 * nothing a reassignment would not overwrite anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropForeign(['completed_driver_id']);
            $table->foreign('completed_driver_id', 'jd_completed_driver_foreign')
                ->references('id')->on('drivers')->restrictOnDelete();
        });

        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropForeign('jd_tour_guide_foreign');
            $table->foreign('tour_guide_id', 'jd_tour_guide_foreign')
                ->references('id')->on('tour_guides')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropForeign('jd_completed_driver_foreign');
            $table->foreign('completed_driver_id')
                ->references('id')->on('drivers')->nullOnDelete();
        });

        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropForeign('jd_tour_guide_foreign');
            $table->foreign('tour_guide_id', 'jd_tour_guide_foreign')
                ->references('id')->on('tour_guides')->nullOnDelete();
        });
    }
};
