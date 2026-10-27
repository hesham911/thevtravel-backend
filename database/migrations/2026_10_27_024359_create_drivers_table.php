<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The drivers who carry out transportation bookings.
 *
 * A driver and the car they drive are one record on purpose: in this
 * operation a driver always arrives in the same vehicle, so a separate
 * Vehicles module would only ever hold one row per driver and force a join
 * for information the dispatcher reads on every screen.
 *
 * Drivers exist only inside the dashboard: there is no driver login, no
 * driver-facing API and no credentials column here. Rows are never hard
 * deleted once they carry bookings — a settled trip has to keep naming the
 * driver who performed it (see DriverPolicy::delete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drivers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            // Stored as the operator typed it. There is no OTP, no login and
            // no uniqueness requirement on a driver's number, so the
            // phone_numbers ledger (which exists for verifiable, owner-bound
            // numbers) would add a join and a verification lifecycle this
            // module has no use for.
            $table->string('phone_number', 32);
            $table->string('whatsapp_number', 32)->nullable();

            // ── The one vehicle permanently associated with this driver ──
            $table->string('car_type', 100);
            $table->string('car_make_model', 150);
            $table->string('license_plate', 32);
            $table->unsignedTinyInteger('passenger_capacity');
            $table->unsignedTinyInteger('luggage_capacity')->nullable();

            $table->boolean('is_active')->default(true);
            $table->text('internal_notes')->nullable();

            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index('is_active');
            $table->index('name');
            $table->index('license_plate');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drivers');
    }
};
