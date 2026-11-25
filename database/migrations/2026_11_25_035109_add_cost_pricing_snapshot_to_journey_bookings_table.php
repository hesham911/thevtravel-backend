<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the cost-based model used to arrive at this booking's price, frozen
 * beside the figures it produced.
 *
 * The existing four price columns already say WHAT was quoted. These say WHY,
 * and they are what makes "a rate change affects new quotes only" a
 * guarantee rather than an intention: the rate, the markup and the costs
 * that were in force are written here once and never read from the journey
 * row again.
 *
 * Every column is NULLABLE, and null is meaningful rather than missing: it
 * says this booking was priced by the old per-person catalogue model. The 24
 * bookings that already exist are left exactly as they are. There is no
 * backfill, because filling these in for them would mean inventing a booking
 * type, an exchange rate and a cost breakdown that nobody ever applied —
 * fabricated history reads identically to real history, which is the problem.
 * Every screen that reads these columns treats null as "legacy pricing", not
 * as an error.
 *
 * `journey_departure_id` is the one place a booking's membership of a merged
 * departure is recorded. One column, so a booking cannot be on two
 * departures at once by construction.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_bookings', function (Blueprint $table): void {
            // 'private' or 'group' — what the customer chose, stored as
            // chosen. Never re-derived from the traveller count afterwards.
            $table->string('booking_type', 16)->nullable()->after('children_count');
            // adults + children, including infants. Stored rather than
            // derived because it is what the vehicle and the cost lines were
            // calculated from, and a later edit to either count must not
            // silently change what the price was based on.
            $table->unsignedSmallInteger('traveler_count')->nullable()->after('booking_type');
            $table->string('vehicle_category', 24)->nullable()->after('traveler_count');

            // Which calculation produced the figures. A named version rather
            // than a boolean, so the next model can be told apart from this
            // one without guessing from which columns happen to be filled.
            $table->string('pricing_model_version', 32)->nullable()->after('original_price_breakdown');
            // The rate in force at the moment of quoting. This column is
            // what stops a corrected rate from rewriting a customer's price.
            $table->decimal('egp_per_usd_used', 12, 4)->nullable()->after('pricing_model_version');
            $table->decimal('markup_percentage_used', 5, 2)->nullable()->after('egp_per_usd_used');
            // The operating cost this booking was priced from: EGP as the
            // suppliers are paid, and the USD equivalent at the rate above,
            // so margin can be read without re-dividing.
            $table->decimal('operating_cost_egp', 12, 2)->nullable()->after('markup_percentage_used');
            $table->decimal('operating_cost_usd', 10, 2)->nullable()->after('operating_cost_egp');

            // ── Operational departure ──────────────────────────────────
            // Null for every Private booking and for any Group booking not
            // yet merged. nullOnDelete rather than restrict: deleting a
            // departure must never be able to take a customer's booking
            // with it.
            $table->foreignId('journey_departure_id')->nullable()->after('journey_id');
            $table->foreign('journey_departure_id', 'jb_departure_foreign')
                ->references('id')
                ->on('journey_departures')
                ->nullOnDelete();

            $table->index(['journey_departure_id'], 'jb_departure_index');
        });
    }

    public function down(): void
    {
        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->dropForeign('jb_departure_foreign');
            $table->dropIndex('jb_departure_index');
            $table->dropColumn([
                'booking_type',
                'traveler_count',
                'vehicle_category',
                'pricing_model_version',
                'egp_per_usd_used',
                'markup_percentage_used',
                'operating_cost_egp',
                'operating_cost_usd',
                'journey_departure_id',
            ]);
        });
    }
};
