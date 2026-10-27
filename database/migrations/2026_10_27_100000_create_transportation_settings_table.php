<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The transportation module's one settings row.
 *
 * Only one setting lives here so far, and it is the one every driver's
 * earnings depend on: the single commission percentage every driver is paid
 * at. A dedicated single-row table rather than a generic `settings` row for
 * the same reasons google_analytics_settings has one — it keeps a financial
 * control off the Website Settings page's auto-generated group tabs and out
 * of the public settings endpoint, and it gives the column a real decimal
 * type instead of a string that would have to be trusted.
 *
 * `driver_commission_percentage` is NULLABLE and is seeded NULL on purpose.
 * Null means "not configured yet", and booking completion refuses to run
 * while it is null rather than quietly treating it as 0% and silently
 * writing away a driver's earnings. No business rate is invented here: an
 * administrator types the real one once, and this migration never overwrites
 * it — insertOrIgnore means a re-run against a database that already holds
 * the row is a no-op.
 *
 * Changing the percentage affects FUTURE completions only. A completed
 * booking carries its own snapshot of the percentage and the amount (see
 * transportation_bookings), so nothing stored here can rewrite history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transportation_settings', function (Blueprint $table): void {
            $table->id();
            // 5,2 — 0.00 to 100.00, checked in range by the settings page and
            // by the action that reads it.
            $table->decimal('driver_commission_percentage', 5, 2)->nullable();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
        });

        DB::table('transportation_settings')->insertOrIgnore([
            'id' => 1,
            'driver_commission_percentage' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('transportation_settings');
    }
};
