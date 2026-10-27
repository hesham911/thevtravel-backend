<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The record that a driver took the fare from the customer in cash.
 *
 * This is the only thing in the system that says a customer paid. A
 * confirmed price is an agreement and a completed trip is an operational
 * fact; neither is evidence of money, which is why this is its own table and
 * not a flag on the booking. Collection and completion stay separate events
 * in both directions: a trip can be completed with no collection recorded
 * (the dashboard flags it), and a fare can be collected before the trip runs.
 *
 * One full-fare collection per booking, for this release. The unique index on
 * `transportation_booking_id` is what enforces it — not a check in the
 * action, which two concurrent submissions of the same modal would both
 * pass. Partial collections are deliberately out of scope: the amount must
 * equal the agreed fare, so there is nothing to split.
 *
 * `driver_id` is the driver who actually took the money, frozen here at the
 * moment it is recorded. It is NOT read through the booking: reassigning a
 * booking's driver afterwards must not silently move someone else's cash
 * liability onto a driver who never held it. restrictOnDelete, because this
 * row is the evidence that a particular person is holding company money.
 *
 * Immutable once posted. Nothing updates or deletes a row here — a
 * cancellation after collection, or a correction, is a separate entry in
 * transportation_collection_refunds, so the original liability stays visible
 * in reporting instead of disappearing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transportation_customer_collections', function (Blueprint $table): void {
            $table->id();
            // Named explicitly: the derived constraint name would exceed
            // MySQL's 64-character identifier limit, as on the assignments
            // table.
            $table->foreignId('transportation_booking_id')->unique('tcc_booking_unique');
            $table->foreign('transportation_booking_id', 'tcc_booking_foreign')
                ->references('id')
                ->on('transportation_bookings')
                ->restrictOnDelete();
            $table->foreignId('driver_id');
            $table->foreign('driver_id', 'tcc_driver_foreign')
                ->references('id')
                ->on('drivers')
                ->restrictOnDelete();
            $table->decimal('amount_usd', 10, 2);
            $table->char('currency', 3)->default('USD');
            $table->dateTime('collected_at');
            $table->foreignId('recorded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            // The statement query asks "what did this driver collect between
            // these two dates", which is exactly this index.
            $table->index(['driver_id', 'collected_at'], 'tcc_driver_collected_index');
            $table->index('collected_at', 'tcc_collected_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transportation_customer_collections');
    }
};
