<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class LuxorDayTripFromHurghadaSeeder extends Seeder
{
    public function run(): void
    {
        app(OfficialJourneySeeder::class)->runForSlug('luxor-day-trip-from-hurghada');
    }
}
