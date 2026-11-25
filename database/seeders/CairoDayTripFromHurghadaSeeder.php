<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class CairoDayTripFromHurghadaSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        app(OfficialJourneySeeder::class)->runForSlug('cairo-day-trip-from-hurghada');
    }
}
