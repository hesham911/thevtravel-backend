<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records the authorization for putting a private booking on a shared
 * departure.
 *
 * Why this exists
 * ---------------
 * Every booking now needs a departure to be operated at all: the driver, the
 * guide and their fees belong to the operation, so a booking with no
 * departure has nobody driving it. A private booking therefore gets a
 * departure of its own — one booking, one van, which is simply a departure
 * with a single passenger list and needs no separate data model.
 *
 * Occasionally the office genuinely does put a private customer onto a shared
 * van: the customer agreed to it, or the operation changed on the morning.
 * That is a real decision with a real reason, and the customer was sold an
 * exclusive vehicle, so it is not allowed to happen silently. These three
 * columns are what makes it a recorded decision rather than a side effect:
 * who allowed it, when, and why.
 *
 * What it deliberately does NOT do: nothing here touches the booking's type,
 * price, quotation or breakdown. The customer's agreement is unchanged — they
 * remain a private booking at the private price. Only the operation is
 * shared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->timestamp('shared_departure_authorized_at')->nullable()->after('journey_departure_id');
            // The constraint is named explicitly: the generated name for this
            // table and column would exceed MySQL's 64-character limit for an
            // identifier and the migration would fail on the foreign key
            // after having already added the columns.
            $table->foreignId('shared_departure_authorized_by_admin_id')->nullable()
                ->after('shared_departure_authorized_at');
            $table->foreign('shared_departure_authorized_by_admin_id', 'jb_shared_departure_admin_foreign')
                ->references('id')->on('admins')->nullOnDelete();
            $table->text('shared_departure_authorization_note')->nullable()
                ->after('shared_departure_authorized_by_admin_id');
        });
    }

    public function down(): void
    {
        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->dropForeign('jb_shared_departure_admin_foreign');
        });

        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->dropColumn([
                'shared_departure_authorized_at',
                'shared_departure_authorized_by_admin_id',
                'shared_departure_authorization_note',
            ]);
        });
    }
};
