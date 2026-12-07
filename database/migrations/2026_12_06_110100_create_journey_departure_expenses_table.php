<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a departure actually cost, itemised, one row per expense.
 *
 * Why the four fixed columns had to go
 * ------------------------------------
 * The journey's ESTIMATED costs are already arbitrary: an administrator
 * defines whatever expense items the operation has — permits, lunches,
 * museum admission, balloon services, a boat — and gives each one a name, an
 * amount and a basis. The realised side had four columns: vehicle, permits,
 * meals, and `extra`. So a journey with five real expenses could record two
 * of them by name and had to pile the other three into one unexplained
 * `extra` figure. The actual cost report could then never be compared with
 * the budget it was meant to test, which is the only thing an actual cost
 * report is for.
 *
 * The vehicle column went with them, for a different reason: the vehicle and
 * the driver are one combined agreed EGP fee on the departure, and a second
 * place to record the van could only double-count it.
 *
 * `item_key` is the link back to the budget
 * -----------------------------------------
 * When a real expense corresponds to a configured estimate, this holds that
 * item's opaque stable identity, so budget and actual can be compared line
 * by line even after the item is renamed. It is null for an expense nobody
 * planned, which is an ordinary thing for an operation to have. One actual
 * line per configured item is enforced by the unique index; MySQL permits
 * any number of NULLs in a unique index, so unplanned lines stay unlimited
 * by the same constraint that keeps planned ones single.
 *
 * `label` is frozen, not looked up. A completed departure's cost report must
 * read the same in a year's time, and the item it refers to may by then have
 * been renamed or removed from the journey altogether.
 *
 * Unknown, zero, and did-not-happen are three different answers
 * -------------------------------------------------------------
 * `status` says which, and the amount is constrained to match:
 *
 *   pending       nobody has established what this cost. amount is null,
 *                 and the departure's actual profit stays incomplete.
 *   incurred      a real figure, which may legitimately be 0.00 — a
 *                 confirmed zero is a statement, not a gap.
 *   not_incurred  the service was not used. amount is null, and this line
 *                 contributes nothing without making the total unknown.
 *
 * Substituting zero for an unknown cost is the single most dangerous thing a
 * margin report can do, because it reads as a profit and nobody questions
 * it. Hence three states rather than a nullable number.
 *
 * Append-mostly, not append-only: an expense figure is a correction of fact
 * rather than a cash movement, so a recorded line may be amended by an
 * authorised administrator and the activity trail carries what changed. That
 * is deliberately unlike a customer collection, which is evidence that money
 * moved and is never edited.
 */
return new class extends Migration
{
    /**
     * The fixed realised-cost columns this table replaces.
     *
     * @var list<string>
     */
    private const REPLACED_COLUMNS = [
        'actual_permit_cost_egp',
        'actual_meal_cost_egp',
        'actual_extra_cost_egp',
    ];

    public function up(): void
    {
        $this->assertNoRecordedActualsWouldBeLost();

        Schema::create('journey_departure_expenses', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('journey_departure_id');
            // Named explicitly: the generated identifier for this table and
            // column exceeds MySQL's 64-character limit and the migration
            // would fail after having already created the table.
            $table->foreign('journey_departure_id', 'jde_departure_foreign')
                ->references('id')->on('journey_departures')->cascadeOnDelete();

            // The configured estimate this corresponds to, if any. Opaque
            // and system-managed, exactly as on the journey.
            $table->string('item_key', 64)->nullable();
            // Frozen at the moment of recording, never resolved later.
            $table->string('label');

            $table->string('status', 16)->default('pending');
            // Null means unknown or not incurred — which of the two is the
            // status's job to say. It is never a substitute for zero.
            $table->decimal('amount_egp', 10, 2)->nullable();

            $table->date('incurred_on')->nullable();
            $table->text('notes')->nullable();

            $table->foreignId('recorded_by_admin_id')->nullable()->constrained('admins')->nullOnDelete();
            $table->timestamps();

            $table->unique(['journey_departure_id', 'item_key'], 'jde_departure_item_unique');
            $table->index(['journey_departure_id', 'status'], 'jde_departure_status_index');
        });

        Schema::table('journey_departures', function (Blueprint $table): void {
            foreach (self::REPLACED_COLUMNS as $column) {
                if (Schema::hasColumn('journey_departures', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('journey_departures', function (Blueprint $table): void {
            $table->decimal('actual_permit_cost_egp', 10, 2)->nullable()->after('vehicle_category');
            $table->decimal('actual_meal_cost_egp', 10, 2)->nullable()->after('actual_permit_cost_egp');
            $table->decimal('actual_extra_cost_egp', 10, 2)->nullable()->after('actual_meal_cost_egp');
        });

        // Schema only, and it says so plainly: itemised expenses are NOT
        // folded back into three buckets, because deciding which named
        // expense was a "permit" and which was an "extra" is a judgement the
        // migration has no basis to make.
        Schema::dropIfExists('journey_departure_expenses');
    }

    /**
     * Refuses to drop a column that still holds a figure, naming how many
     * rows. Checked against the live table rather than assumed from an
     * environment name, so the same migration is safe wherever it runs.
     */
    private function assertNoRecordedActualsWouldBeLost(): void
    {
        $occupied = 0;

        foreach (self::REPLACED_COLUMNS as $column) {
            if (Schema::hasColumn('journey_departures', $column)) {
                $occupied += DB::table('journey_departures')->whereNotNull($column)->count();
            }
        }

        if ($occupied > 0) {
            throw new RuntimeException(
                "Refusing to replace the fixed realised-cost columns: $occupied recorded figure(s) remain. "
                .'A bucket called "extra" cannot be split into the named expenses it was standing in for, so '
                .'these must be re-entered as itemised expenses deliberately first. Nothing has been changed.'
            );
        }
    }
};
