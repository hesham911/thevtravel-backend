<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record that a driver took the journey's full price from the customer
 * in cash, at the start of the journey.
 *
 * The journey counterpart of transportation_customer_collections, and
 * deliberately its own table rather than a second meaning for that one: the
 * transportation table's foreign key, its unique index and every query in
 * the existing ledger are built around a transportation booking, and
 * widening them would put live transportation balances at risk for no gain.
 * The two tables are two sources for one ledger, which is where they meet
 * (see DriverLedger).
 *
 * Everything else is identical on purpose, because the accounting is:
 *
 *  - This is the only thing that says a customer paid. A confirmed price is
 *    an agreement and a completed journey is an operational fact; neither is
 *    evidence of money.
 *  - One full collection per booking, enforced by the unique index rather
 *    than by a check in the action, which two concurrent submissions of the
 *    same modal would both pass.
 *  - `driver_id` is the driver who actually took the money, frozen here. It
 *    is never read through the booking: reassigning a booking afterwards
 *    must not move someone else's cash liability onto a driver who never
 *    held it.
 *  - Immutable once posted. Corrections are a separate recorded entry, so
 *    the original liability stays visible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_customer_collections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('journey_booking_id')->unique('jcc_booking_unique');
            $table->foreign('journey_booking_id', 'jcc_booking_foreign')
                ->references('id')
                ->on('journey_bookings')
                ->restrictOnDelete();
            $table->foreignId('driver_id');
            $table->foreign('driver_id', 'jcc_driver_foreign')
                ->references('id')
                ->on('drivers')
                ->restrictOnDelete();
            $table->decimal('amount', 10, 2);
            // Always USD, like the transfer collections beside it.
            $table->char('currency', 3)->default('USD');
            $table->dateTime('collected_at');
            $table->foreignId('recorded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['driver_id', 'collected_at'], 'jcc_driver_collected_index');
            $table->index('collected_at', 'jcc_collected_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_customer_collections');
    }
};
