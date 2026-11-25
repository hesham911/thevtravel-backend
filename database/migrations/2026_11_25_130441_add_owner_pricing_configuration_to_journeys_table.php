<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner-configured operating costs and per-passenger-count markups.
 *
 * The three cost columns this replaces (permits, lunch, guide) are left in
 * place and untouched: historical bookings carry their own snapshots, and
 * the columns are what the activity log's "previous" values refer to. Only
 * the forward-looking configuration moves into the two JSON columns.
 */
return new class extends Migration
{
    /**
     * Legacy fixed cost columns, in display order, with the basis each one
     * has always been charged on and a human name per locale. The owner
     * never sees the column name — the item keeps it only as its stable
     * identity.
     *
     * @var array<string, array{basis: string, label: array<string, string>}>
     */
    private const LEGACY_COSTS = [
        'permit_cost_per_traveler_egp' => [
            'basis' => 'per_traveler',
            'label' => ['en' => 'Attraction permits', 'ar' => 'تصاريح المزارات'],
        ],
        'meal_cost_per_traveler_egp' => [
            'basis' => 'per_traveler',
            'label' => ['en' => 'Lunch', 'ar' => 'الغداء'],
        ],
        'guide_cost_egp' => [
            'basis' => 'per_departure',
            'label' => ['en' => 'Tour guide', 'ar' => 'المرشد السياحي'],
        ],
    ];

    public function up(): void
    {
        Schema::table('journeys', function (Blueprint $table): void {
            $table->json('operating_cost_items')->nullable();
            $table->json('passenger_markups')->nullable();
        });

        DB::table('journeys')->orderBy('id')->chunkById(100, function ($journeys): void {
            foreach ($journeys as $journey) {
                DB::table('journeys')->where('id', $journey->id)->update([
                    'operating_cost_items' => json_encode($this->costItems($journey), JSON_UNESCAPED_UNICODE),
                    'passenger_markups' => json_encode($this->markups($journey), JSON_FORCE_OBJECT),
                ]);
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Owner pricing configuration must be retained.');
    }

    /**
     * The journey's existing fixed costs as owner-editable items.
     *
     * A column left empty produces no item rather than an enabled item with
     * no amount: an unconfigured journey stays unconfigured, and the owner
     * is not handed a row that blocks every price until they fill it in.
     *
     * @return list<array<string, mixed>>
     */
    private function costItems(object $journey): array
    {
        $items = [];

        foreach (self::LEGACY_COSTS as $column => $cost) {
            if ($journey->$column === null) {
                continue;
            }

            $items[] = [
                'key' => $column,
                'label' => $cost['label'],
                'cost_egp' => $journey->$column,
                'basis' => $cost['basis'],
                'applicability' => 'both',
                'enabled' => true,
            ];
        }

        return $items;
    }

    /**
     * The two markup percentages spread across the counts each one governed.
     *
     * Every count the journey could already be sold at keeps exactly the
     * percentage it was sold at, so no price moves on deployment. Counts the
     * journey had no markup for stay absent, which reads as unconfigured.
     *
     * @return array<int, string>
     */
    private function markups(object $journey): array
    {
        $markups = [];

        foreach (range(1, (int) config('journeys.party.group_max')) as $count) {
            $markup = $count <= (int) config('journeys.party.private_max')
                ? $journey->private_markup_percentage
                : $journey->group_markup_percentage;

            if ($markup !== null) {
                $markups[$count] = $markup;
            }
        }

        return $markups;
    }
};
