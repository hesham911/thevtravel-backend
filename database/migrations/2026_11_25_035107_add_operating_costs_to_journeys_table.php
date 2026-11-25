<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a journey actually costs to run, per journey, in Egyptian pounds.
 *
 * The catalogue used to carry one number — `base_adult_price` — which an
 * administrator typed. These columns replace that guess with the operation's
 * own arithmetic: the adult price is now derived from what the day costs
 * plus a markup, so a journey cannot be sold below cost without somebody
 * having decided to.
 *
 * Why per journey rather than global: a permit at Luxor is not a permit at
 * Giza, and a far destination burns more fuel. The costs that vary by
 * journey live on the journey. The one figure that does not — the exchange
 * rate — lives in journey_pricing_settings.
 *
 * Why EGP: these are what suppliers are paid in. They are NOT customer
 * prices and are never shown to a customer or returned by a public endpoint.
 * `currency` on this table still means USD and still only describes the
 * selling side; the `_egp` suffix on every column here is the whole contract,
 * which is why none of them reuses that column.
 *
 * Every column is NULLABLE with no default, and null means NOT CONFIGURED.
 * A journey missing any cost its party size needs cannot be quoted at all —
 * it is not quoted at zero, and it does not fall back to `base_adult_price`,
 * because a stale catalogue number presented as a bookable price is the one
 * outcome worth preventing. `base_adult_price` itself is left in place and
 * untouched: 24 historical bookings record the figure they were sold at, and
 * dropping the column would make those snapshots unreadable.
 *
 * `minibus_cost_egp` null is the expected state for most journeys today: the
 * operation has not priced a minibus yet, so a 9–16 traveller booking is
 * refused on those journeys rather than quoted from the microbus's cost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            // ── Per traveller ────────────────────────────────────────────
            // Multiplied by EVERY traveller, infants included: a permit is
            // issued per head and a lunch is bought per head, whatever the
            // customer is charged for that head.
            $table->decimal('permit_cost_per_traveler_egp', 10, 2)->nullable()->after('currency');
            $table->decimal('meal_cost_per_traveler_egp', 10, 2)->nullable()->after('permit_cost_per_traveler_egp');

            // ── Per departure ───────────────────────────────────────────
            // One vehicle and one guide per departure, never one per
            // booking: two merged Group bookings share both.
            $table->decimal('private_vehicle_cost_egp', 10, 2)->nullable()->after('meal_cost_per_traveler_egp');
            $table->decimal('microbus_cost_egp', 10, 2)->nullable()->after('private_vehicle_cost_egp');
            $table->decimal('minibus_cost_egp', 10, 2)->nullable()->after('microbus_cost_egp');
            $table->decimal('guide_cost_egp', 10, 2)->nullable()->after('minibus_cost_egp');

            // ── Markup ──────────────────────────────────────────────────
            // Added to operating cost, not taken as a margin on revenue:
            // 35% means cost × 1.35, which is a ~26% gross margin. The two
            // are different numbers and the preview shows both so nobody has
            // to work out which one they are reading.
            $table->decimal('private_markup_percentage', 5, 2)->nullable()->after('guide_cost_egp');
            $table->decimal('group_markup_percentage', 5, 2)->nullable()->after('private_markup_percentage');
        });
    }

    public function down(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            $table->dropColumn([
                'permit_cost_per_traveler_egp',
                'meal_cost_per_traveler_egp',
                'private_vehicle_cost_egp',
                'microbus_cost_egp',
                'minibus_cost_egp',
                'guide_cost_egp',
                'private_markup_percentage',
                'group_markup_percentage',
            ]);
        });
    }
};
