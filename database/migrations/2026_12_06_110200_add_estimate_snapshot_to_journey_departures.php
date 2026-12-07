<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freezes a completed departure's budget, so its financial report stays
 * reproducible.
 *
 * The defect this corrects
 * -----------------------
 * A departure's estimated cost and expected profit were recomputed every
 * time anybody looked, from the journey's CURRENT configuration at the
 * CURRENT exchange rate. So editing a journey's microbus cost, renaming an
 * expense item, disabling one, or the office updating the exchange rate
 * silently rewrote the budget of every operation that had already run. The
 * actual-versus-estimated variance on a completed departure was therefore
 * not a fact about that morning at all — it moved whenever the configuration
 * did, which makes it worthless as a management figure and actively
 * misleading as a historical one.
 *
 * A live estimate is still exactly right while a departure is being planned:
 * that is what a budget is for, and it should follow the configuration. What
 * cannot keep moving is the budget of an operation that has already
 * happened. So the estimate is computed live until completion and frozen at
 * it — the latest operational milestone at which it is still meaningful, and
 * the one after which nobody is planning anything.
 *
 * What is frozen
 * --------------
 * Enough to reproduce the whole figure without consulting the journey again:
 * the vehicle and its cost, every expense line with its item identity, its
 * label as it read that day, its basis and the quantity applied, the
 * selected options each booking had agreed, the exchange rate used, and the
 * totals and expected profit that came out. A later rename, deletion or rate
 * change cannot reach any of it.
 *
 * Deliberately NOT the booking quotation snapshot. That records what one
 * customer agreed to pay and already exists on the booking; this records
 * what the company expected one operation to cost. They are two different
 * financial events about two different parties, and merging them into one
 * structure would produce a figure that is neither.
 *
 * JSON rather than rows: the snapshot is written once, read whole, and never
 * queried line by line. Rows would buy filtering nobody does, at the cost of
 * a second table whose referential integrity has to be maintained against
 * items that may no longer exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->json('estimate_snapshot')->nullable()->after('reporting_egp_per_usd');
            $table->timestamp('estimate_frozen_at')->nullable()->after('estimate_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->dropColumn(['estimate_snapshot', 'estimate_frozen_at']);
        });
    }
};
