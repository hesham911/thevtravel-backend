<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes three structures that are no longer anybody's source of truth.
 *
 * 1. journeys.expense_components — a second list of the same thing
 * ----------------------------------------------------------------
 * A mandatory operating expense was stored in two columns. The owner's
 * pricing form writes `operating_cost_items` and empties
 * `expense_components` on every save, but every reader still had to merge
 * both lists, every validator had to check both, and the pricing SQL had to
 * sum both. Two columns holding the same kind of row is a duplicated source
 * of truth: the day something writes one and reads the other, an expense is
 * charged twice or not at all.
 *
 * The rows are MOVED, not dropped: a journey that has not been through the
 * owner's form since the consolidation still keeps its expenses here, and
 * they are real costs. A key already present in `operating_cost_items` wins
 * and the duplicate is discarded, because that is the same expense and
 * carrying it twice is the defect being removed. Anything that cannot be
 * moved safely stops the migration rather than being thrown away.
 *
 * 2. journey_bookings.traveler_count — a stored sum
 * ------------------------------------------------
 * Exactly `adults_count + children_count`, which the model already exposes
 * as `total_travellers`. A stored copy of a sum of two columns beside it can
 * only ever disagree with them, and the one thing nobody checks is whether
 * it still agrees. What the customer was QUOTED for is a different fact and
 * is kept, in the booking's own immutable price snapshot.
 *
 * What is deliberately kept
 * -------------------------
 * `journeys.base_adult_price` stays. It is historical, not redundant: no
 * price is derived from it — the catalogue and the API publish the figure
 * the operating costs produce — but it is content the owner entered, the
 * journey importer is required to preserve it, and the admin form shows it
 * read-only so somebody looking at an old booking can see where its figure
 * came from. Removing it would delete owner-entered data to tidy a name.
 *
 * `journey_bookings.vehicle_category` stays. It is not redundant: it records
 * the vehicle the customer's quote was calculated for, which a departure may
 * legitimately differ from once bookings merge. It is historical, and the
 * operational decision is read from the departure, never from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->moveLegacyExpenseComponents();

        Schema::table('journeys', function (Blueprint $table): void {
            if (Schema::hasColumn('journeys', 'expense_components')) {
                $table->dropColumn('expense_components');
            }

        });

        Schema::table('journey_bookings', function (Blueprint $table): void {
            if (Schema::hasColumn('journey_bookings', 'traveler_count')) {
                $table->dropColumn('traveler_count');
            }
        });
    }

    public function down(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            $table->json('expense_components')->nullable()->after('operating_cost_items');
        });

        Schema::table('journey_bookings', function (Blueprint $table): void {
            $table->unsignedInteger('traveler_count')->default(1)->after('children_count');
        });

        // Schema only, and it says so. The moved expenses are not moved
        // back: they are now in the one list every reader uses, and copying
        // them into a second list is how they came to be charged twice.
        DB::table('journey_bookings')->update([
            'traveler_count' => DB::raw('adults_count + children_count'),
        ]);
    }

    /**
     * Folds the legacy list into the one the whole system reads.
     *
     * Refuses rather than guessing where a row cannot be identified: an
     * expense with no stable key cannot be matched against a budget line or
     * an actual cost, and inventing one here would attach a key to a cost
     * that historical records already name differently.
     */
    private function moveLegacyExpenseComponents(): void
    {
        if (! Schema::hasColumn('journeys', 'expense_components')) {
            return;
        }

        $rows = DB::table('journeys')->select('id', 'operating_cost_items', 'expense_components')->get();
        $unkeyed = [];

        // Checked over every journey BEFORE anything is written: a refusal
        // halfway through would leave some journeys consolidated and some
        // not, and MySQL will not roll the DDL that follows back either.
        foreach ($rows as $row) {
            $legacy = json_decode((string) ($row->expense_components ?? '[]'), true);

            foreach (is_array($legacy) ? $legacy : [] as $item) {
                if (is_array($item) && ! filled($item['key'] ?? null)) {
                    $unkeyed[] = (string) $row->id;
                }
            }
        }

        if ($unkeyed !== []) {
            throw new RuntimeException(
                'Refusing to drop journeys.expense_components: journey(s) '.implode(', ', array_unique($unkeyed))
                .' hold a legacy expense with no stable key, which cannot be matched to a budget line or an '
                .'actual cost. Give each one a key through the pricing form first. Nothing has been changed.'
            );
        }

        foreach ($rows as $row) {
            $legacy = json_decode((string) ($row->expense_components ?? '[]'), true);

            if (! is_array($legacy) || $legacy === []) {
                continue;
            }

            $items = json_decode((string) ($row->operating_cost_items ?? '[]'), true);
            $items = is_array($items) ? $items : [];
            $keys = array_filter(array_column($items, 'key'), 'is_string');

            foreach ($legacy as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $key = $item['key'] ?? null;

                // The same expense already in the list it is being moved
                // into. Carrying it twice is the defect, so the duplicate
                // goes rather than being appended.
                if (in_array($key, $keys, true)) {
                    continue;
                }

                $keys[] = $key;
                $items[] = $item;
            }

            DB::table('journeys')->where('id', $row->id)->update([
                'operating_cost_items' => json_encode($items),
                'expense_components' => json_encode([]),
            ]);
        }
    }
};
