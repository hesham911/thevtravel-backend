<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call([
            RolesPermissionsSeeder::class,
            SuperAdminSeeder::class,
            CmsSeeder::class,
            PageSectionSeeder::class,
            ContactUsSeeder::class,
            ServicesSeeder::class,
            ProjectsSeeder::class,
            TeamMembersSeeder::class,
            TestimonialsSeeder::class,
            HomeSeeder::class,
            AboutUsSeeder::class,
            ServicesPageSeeder::class,
            ProjectsPageSeeder::class,
            JobsPageSeeder::class,
            BookingCallSeeder::class,
            CareerSeeder::class,
        ]);
    }
}
