<?php

use App\Enums\Journeys\JourneyDepartureStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One actual execution of a journey on one date: a vehicle, a guide, and the
 * Group bookings travelling together on it.
 *
 * Why this table exists. A Group customer agreed to share transportation, so
 * two bookings of four can go out as one microbus with one guide. Without a
 * departure the operation would pay a vehicle and a guide twice for a single
 * van, and the books would show a loss that never happened. Costs that are
 * per departure belong to the departure; costs that are per traveller stay
 * proportional to the bookings on it.
 *
 * Group only. A Private booking is an exclusive vehicle by definition and is
 * never merged with another customer's; it carries its own vehicle and guide
 * cost in its own price snapshot and needs nothing here.
 *
 * What merging does NOT do: it does not touch a single customer price,
 * discount, exchange rate or booking status. A booking's financial record is
 * fixed when it is created and the departure is a layer above it — which is
 * why the revenue figures here are read from the bookings' own snapshots
 * rather than recomputed.
 *
 * Estimated vs realised. The vehicle and guide figures derived from the
 * journey's configured costs are an ESTIMATE at today's exchange rate. The
 * `actual_*` columns are what was really paid, entered by hand afterwards.
 * They are kept apart deliberately: an estimate that quietly becomes the
 * accounting record is how a margin report stops meaning anything.
 *
 * A booking's membership lives on journey_bookings.journey_departure_id — one
 * nullable column, so "already assigned to another departure" is a fact the
 * schema enforces rather than a rule the application remembers to check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journey_departures', function (Blueprint $table): void {
            $table->id();
            // Quoted in the operations room and on a driver's manifest.
            // Opaque and random for the same reason a booking reference is.
            $table->string('reference', 24)->unique();
            $table->string('status', 16)->default(JourneyDepartureStatus::Planned->value);

            $table->foreignId('journey_id');
            $table->foreign('journey_id', 'jd_journey_foreign')
                ->references('id')
                ->on('journeys')
                ->restrictOnDelete();

            // The operational date. Every booking assigned must travel on
            // it: a departure is one van leaving on one morning.
            $table->date('departure_date');

            // The vehicle actually going out. Derived from the combined
            // traveller count when the departure is created and re-derived
            // as bookings are added, but storable on its own so an
            // administrator can record the larger vehicle they really hired.
            $table->string('vehicle_category', 24)->nullable();

            // ── What was really paid ────────────────────────────────────
            // Null means "not recorded yet", never zero. Read beside the
            // estimate, never instead of it.
            $table->decimal('actual_vehicle_cost_egp', 10, 2)->nullable();
            $table->decimal('actual_guide_cost_egp', 10, 2)->nullable();
            $table->decimal('actual_permit_cost_egp', 10, 2)->nullable();
            $table->decimal('actual_meal_cost_egp', 10, 2)->nullable();
            $table->text('actual_cost_notes')->nullable();

            // ── Flagged for a person to look at ────────────────────────
            // Set when something made the departure's own arrangements
            // doubtful — a booking on it was cancelled, or the party grew
            // past the assigned vehicle. Nothing is changed automatically;
            // the flag asks for a decision rather than making one.
            $table->timestamp('needs_review_at')->nullable();
            $table->text('review_reason')->nullable();

            $table->text('notes')->nullable();

            $table->foreignId('created_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->foreignId('updated_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            // The operations list is "what is going out, soonest first".
            $table->index(['journey_id', 'departure_date'], 'jd_journey_date_index');
            $table->index(['departure_date', 'status'], 'jd_date_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journey_departures');
    }
};
