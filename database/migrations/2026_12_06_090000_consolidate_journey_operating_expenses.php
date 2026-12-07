<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * One authoritative representation for a journey's operating expenses.
 *
 * Before this migration a journey carried its guide, permit and meal costs
 * twice: once as three fixed columns, and once — potentially — as rows of
 * `operating_cost_items`. Which of the two was read depended on whether that
 * JSON column happened to be null, so configuring a dynamic expense silently
 * switched the three columns off, and leaving it null made them the only
 * source. Neither state was visible on the pricing form, which stopped
 * offering inputs for the three columns when the expense table replaced
 * them.
 *
 * The consequence was a journey nobody could publish. With no expense rows
 * configured, pricing demanded a guide, permit and meal cost that no screen
 * could any longer set; with rows configured, three stored costs became
 * inert and every price derived from them changed without anybody editing
 * anything. A duplicated source of truth with a hidden mode switch between
 * the two halves.
 *
 * The expense rows win, because they are the representation the owner
 * actually edits and the only one that supports an arbitrary expense. Each
 * configured legacy cost becomes a row on the basis it was charged on — the
 * guide once per departure, permits and meals per traveller — with a
 * generated stable key, so the behaviour is preserved rather than
 * reinterpreted. The three columns are then dropped: a column nothing reads
 * is a figure that disagrees with the price and tells nobody.
 *
 * Vehicle costs are deliberately NOT touched. A party's size decides which
 * of the three vehicles it travels in and a merged departure shares exactly
 * one, neither of which a row on an expense list can express.
 *
 * Reversible in schema but not in data: `down()` puts the three columns back
 * so an older build can boot, and does not attempt to pick three rows out of
 * the expense list again. Rolling back therefore leaves those costs where
 * this migration put them, which is where they are read from.
 */
return new class extends Migration
{
    /**
     * The legacy columns, with the basis each was charged on and the name
     * the migrated row is given. English only: a row's name is editable and
     * translatable afterwards, and inventing translations here would put
     * text in front of customers that nobody approved.
     *
     * @var array<string, array{basis: string, label: string}>
     */
    private const LEGACY_COSTS = [
        'guide_cost_egp' => ['basis' => 'per_departure', 'label' => 'Tour guide'],
        'permit_cost_per_traveler_egp' => ['basis' => 'per_traveler', 'label' => 'Permits and admission'],
        'meal_cost_per_traveler_egp' => ['basis' => 'per_traveler', 'label' => 'Meals'],
    ];

    public function up(): void
    {
        foreach (DB::table('journeys')->select(['id', 'operating_cost_items', ...array_keys(self::LEGACY_COSTS)])->cursor() as $journey) {
            $items = json_decode((string) $journey->operating_cost_items, true);
            $items = is_array($items) ? array_values(array_filter($items, 'is_array')) : [];
            $added = false;

            foreach (self::LEGACY_COSTS as $column => $definition) {
                $cost = $journey->{$column};

                // Null and blank are "never configured", which is not a cost
                // of zero and must not become a row asserting one. A stored
                // 0.00 IS a decision — an approved free cost — and is kept.
                if ($cost === null || $cost === '') {
                    continue;
                }

                $items[] = [
                    'key' => 'item_'.Str::lower(Str::random(12)),
                    'label' => ['en' => $definition['label']],
                    'basis' => $definition['basis'],
                    'cost_egp' => number_format((float) $cost, 2, '.', ''),
                    'applicability' => 'both',
                    'enabled' => true,
                ];
                $added = true;
            }

            if (! $added) {
                continue;
            }

            DB::table('journeys')->where('id', $journey->id)->update([
                'operating_cost_items' => json_encode($items, JSON_UNESCAPED_UNICODE),
            ]);
        }

        Schema::table('journeys', function (Blueprint $table): void {
            $table->dropColumn(array_keys(self::LEGACY_COSTS));
        });
    }

    public function down(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            foreach (array_keys(self::LEGACY_COSTS) as $column) {
                $table->decimal($column, 10, 2)->nullable()->after('minibus_cost_egp');
            }
        });
    }
};
