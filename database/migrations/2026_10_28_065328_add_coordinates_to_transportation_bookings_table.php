<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stores the point a guest actually chose for the pickup and the drop-off,
 * alongside the address text that was already kept.
 *
 * The booking form has always collected coordinates — the map picker emits
 * them and the form holds them — and then dropped them on submission,
 * because the public contract had nowhere to put them. The dispatcher was
 * left with a line of text: "Meet at arrivals gate 4" is a place a human can
 * find, "the third villa on the unnamed road" is not, and a hotel name that
 * exists four times in Cairo is worse than either.
 *
 * Nullable, on purpose and permanently. A guest may type an address instead
 * of placing a pin, the picker clears the coordinates the moment the address
 * is edited by hand (so a pin can never contradict the text beside it), and
 * every booking taken before this column existed has no point to backfill —
 * none is invented. The address text stays the authoritative, guest-readable
 * value; these are the precise location where one was given.
 *
 * Decimal(10, 7) is about a centimetre of resolution, which is far finer
 * than a tap on a phone and leaves no rounding for a dispatcher to wonder
 * about. Deliberately not a spatial type: nothing here does geometry — no
 * distance, no radius, no routing — and a plain pair of decimals is what
 * both the API contract and the map picker exchange.
 *
 * No financial column is touched, and no index is added: these are read when
 * a dispatcher opens one booking, never searched across.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transportation_bookings', function (Blueprint $table): void {
            $table->decimal('pickup_latitude', 10, 7)->nullable()->after('pickup_location');
            $table->decimal('pickup_longitude', 10, 7)->nullable()->after('pickup_latitude');
            $table->decimal('dropoff_latitude', 10, 7)->nullable()->after('dropoff_location');
            $table->decimal('dropoff_longitude', 10, 7)->nullable()->after('dropoff_latitude');
        });
    }

    public function down(): void
    {
        Schema::table('transportation_bookings', function (Blueprint $table): void {
            $table->dropColumn([
                'pickup_latitude',
                'pickup_longitude',
                'dropoff_latitude',
                'dropoff_longitude',
            ]);
        });
    }
};
