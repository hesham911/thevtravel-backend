<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every driver assignment and reassignment a booking has ever had.
 *
 * The booking carries only the current driver, which reassignment
 * overwrites. This table is the record that survives it: who was on the
 * trip before, who is on it now, which administrator made the change and
 * when. It is append-only — nothing in the module updates or deletes a row
 * here — which is what makes it usable as evidence when a settlement is
 * later disputed.
 *
 * Both driver columns are nullable: `previous_driver_id` is null for a first
 * assignment, and `new_driver_id` is null when a driver is removed and the
 * booking goes back to unassigned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transportation_booking_assignments', function (Blueprint $table): void {
            $table->id();
            // Named explicitly: the conventional name MySQL would derive
            // here ("<table>_transportation_booking_id_foreign") is 68
            // characters and exceeds the 64-character identifier limit.
            $table->foreignId('transportation_booking_id');
            $table->foreign('transportation_booking_id', 'tba_booking_foreign')
                ->references('id')
                ->on('transportation_bookings')
                ->cascadeOnDelete();
            $table->foreignId('previous_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->foreignId('new_driver_id')->nullable()->constrained('drivers')->nullOnDelete();
            $table->foreignId('assigned_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->index(['transportation_booking_id', 'created_at'], 'tba_booking_created_index');
            $table->index('new_driver_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transportation_booking_assignments');
    }
};
