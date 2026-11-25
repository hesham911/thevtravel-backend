<?php

namespace Database\Seeders;

use App\Models\JourneyPricingSetting;
use Illuminate\Database\Seeder;

class JourneyPricingSettingSeeder extends Seeder
{
    /**
     * Initialize the approved installation rate without replacing an
     * operator's rate, including an explicitly cleared rate.
     */
    public function run(): void
    {
        JourneyPricingSetting::query()
            ->whereKey(1)
            ->whereNull('egp_per_usd')
            ->whereNull('updated_by_admin_id')
            ->update(['egp_per_usd' => '50.0000']);
    }
}
