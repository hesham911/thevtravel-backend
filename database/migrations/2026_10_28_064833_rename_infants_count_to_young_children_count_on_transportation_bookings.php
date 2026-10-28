<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Renames the third traveller count from `infants_count` to
 * `young_children_count`.
 *
 * The column always held everyone under five — that is the age band the
 * operation and the journey catalogue's pricing both use — but "infants"
 * says "babies", so a guest counting a four-year-old had no row that
 * obviously belonged to them and a dispatcher reading the booking back could
 * not tell whether a toddler had been counted here or under children. The
 * boundaries are not changing: the category is exactly the one the column
 * has always stored, and App\Enums\Transportation\TravelerCategory now
 * states it against the same age bands the pricing policy owns.
 *
 * A rename, deliberately, not a new column plus a copy: every existing row
 * keeps its value in place, so historical bookings read the same before and
 * after, and there is no window in which two columns disagree about how many
 * small children were in the car. Nothing financial is touched — these
 * counts have never taken part in a price, a commission or a settlement.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('transportation_bookings', 'infants_count')) {
            return;
        }

        Schema::table('transportation_bookings', function (Blueprint $table): void {
            $table->renameColumn('infants_count', 'young_children_count');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('transportation_bookings', 'young_children_count')) {
            return;
        }

        Schema::table('transportation_bookings', function (Blueprint $table): void {
            $table->renameColumn('young_children_count', 'infants_count');
        });
    }
};
