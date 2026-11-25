<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The journey module's one pricing settings row: how many Egyptian pounds
 * one US dollar buys.
 *
 * This is the only exchange rate in the application, and it exists because
 * the operation now pays its suppliers in EGP while continuing to sell in
 * USD. The two currencies have separate jobs and never mix: EGP is cost
 * accounting, USD is what the customer is charged, and nothing converts a
 * customer-facing figure back.
 *
 * `egp_per_usd` is NULLABLE and is seeded NULL on purpose. Null means "not
 * configured yet", and quoting refuses to run while it is null rather than
 * inventing a rate — a guessed rate does not produce a wrong-looking price,
 * it produces a plausible one, which is worse. The same rule the
 * transportation commission follows (see transportation_settings).
 *
 * Changing the rate affects FUTURE quotes only. Every booking stores the
 * rate it was priced at (see journey_bookings.egp_per_usd_used), so a
 * correction here can never rewrite what a customer was quoted.
 *
 * A dedicated single-row table rather than a generic `settings` row: it keeps
 * a financial control off the Website Settings page's auto-generated tabs
 * and out of the public settings endpoint, and gives the column a real
 * decimal type rather than a string that would have to be trusted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_pricing_settings', function (Blueprint $table): void {
            $table->id();
            // 12,4 — four decimals because a rate of 50.2375 is a real rate,
            // and the division it feeds is done at a wider scale still.
            $table->decimal('egp_per_usd', 12, 4)->nullable();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();
        });

        // insertOrIgnore: a re-run against a database that already holds the
        // row is a no-op, so a configured rate is never overwritten.
        DB::table('journey_pricing_settings')->insertOrIgnore([
            'id' => 1,
            'egp_per_usd' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_pricing_settings');
    }
};
