<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records whether a journey actually uses a tour guide, and which of its
 * configured expenses that guide's service is.
 *
 * A guide is not a fact about every journey. Some run with a driver alone,
 * some include a guide in the price, and some offer one the customer may
 * add. The previous model treated the guide as a second obligation every
 * departure owed, which meant a journey that never used one could not have
 * its actual cost completed without somebody agreeing a fee for a guide who
 * did not exist, or recording a zero that claimed one did.
 *
 * ONE nullable key, deliberately
 * ------------------------------
 * Null means this journey has no guide service at all: no assignment, no
 * obligation, nothing missing from its reconciliation. A key names one of
 * the journey's own configured expense rows — by the opaque identity the
 * configuration already assigns, never by its name, its translated label or
 * its position — and the list that row is in is what says whether the guide
 * is included in the price or chosen by the customer. A mandatory row
 * applies to every departure; a booking option applies only to a departure
 * somebody actually chose it on.
 *
 * This is the same association `activity_policy.item_key` already uses, for
 * the same reason: which configured row a service is sold as is a property
 * of the service, so it is stored with the service rather than as a flag on
 * every expense or as a classification of them.
 *
 * Nothing is backfilled. A guide service is a commercial decision about a
 * journey, and guessing one from an expense called "guide" would be
 * precisely the name matching this correction forbids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            // 64 characters: the same ceiling the configured item keys and
            // activity_policy.item_key are validated against.
            $table->string('guide_service_item_key', 64)->nullable()->after('activity_policy');
        });
    }

    public function down(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            $table->dropColumn('guide_service_item_key');
        });
    }
};
