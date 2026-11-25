<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class LuxorBalloonTourFromHurghadaSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        app(OfficialJourneySeeder::class)->runForSlug('luxor-balloon-tour-from-hurghada');
    }
}
