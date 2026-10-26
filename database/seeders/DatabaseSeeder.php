<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Each public page has its own seeder, scoped to that page's rows, and
     * they run in the order a visitor meets the site. Every one of them is
     * safe to re-run: see Concerns\SeedsPageContent for the seed-once rules
     * they all follow.
     */
    public function run(): void
    {
        $this->call([
            RolesPermissionsSeeder::class,
            SuperAdminSeeder::class,
            CmsSeeder::class,
            PageSectionSeeder::class,
            SharedContentSeeder::class,
            JourneysPageSeeder::class,
            HomeSeeder::class,
            JourneySeeder::class,
            AboutUsSeeder::class,
            HowBookingWorksSeeder::class,
            FaqSeeder::class,
            ContactUsSeeder::class,
            LegalPagesSeeder::class,
            TestimonialsSeeder::class,
        ]);
    }
}
