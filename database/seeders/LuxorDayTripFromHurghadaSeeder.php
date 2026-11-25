<?php

namespace Database\Seeders;

use App\Models\Journey;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class LuxorDayTripFromHurghadaSeeder extends Seeder
{
    /**
     * Import only this official tour, then fill previously unset costs.
     * Existing editorial values, uploads, status and configured costs belong
     * to the administrator. Conflicts are reported, never overwritten.
     * No exchange rate or unapproved minibus cost is supplied here.
     */
    public function run(): void
    {
        app(OfficialJourneySeeder::class)->runForSlug('luxor-day-trip-from-hurghada');

        DB::transaction(function (): void {
            $journey = Journey::withTrashed()->where('slug', 'luxor-day-trip-from-hurghada')->lockForUpdate()->firstOrFail();

            if ($journey->trashed()) {
                $this->command?->warn('Luxor Highlights is deleted; pricing was left unchanged.');

                return;
            }

            $approved = [
                'permit_cost_per_traveler_egp' => '2500.00',
                'meal_cost_per_traveler_egp' => '500.00',
                'private_vehicle_cost_egp' => '6000.00',
                'microbus_cost_egp' => '9000.00',
                'guide_cost_egp' => '3000.00',
                'private_markup_percentage' => '35.00',
                'group_markup_percentage' => '25.00',
            ];

            foreach ($approved as $column => $value) {
                if ($journey->{$column} === null) {
                    $journey->setAttribute($column, $value);
                } elseif (bccomp((string) $journey->{$column}, $value, 2) !== 0) {
                    $this->command?->warn("Luxor Highlights pricing conflict: {$column}={$journey->{$column}}; approved {$value}. Administrator value preserved.");
                }
            }

            if ($journey->isDirty()) {
                $journey->save();
            }
        });
    }
}
