<?php

namespace Database\Seeders;

use App\Services\Landing\LandingContentCache;
use App\Support\Content\ApprovedContentBaseline;
use App\Support\Seo\SitemapContents;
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
            ApprovedContentSeeder::class,
            CmsSeeder::class,
            OfficialJourneySeeder::class,
            LuxorDayTripFromHurghadaSeeder::class,
            JourneyPricingSettingSeeder::class,
        ]);

        // The captured public baseline is authoritative, including deliberate
        // removals. Foundation defaults are used only before a baseline exists.
        if (! is_file(ApprovedContentBaseline::path())) {
            $this->call([
                PageSectionSeeder::class,
                SharedContentSeeder::class,
                JourneysPageSeeder::class,
                HomeSeeder::class,
                AboutUsSeeder::class,
                HowBookingWorksSeeder::class,
                FaqSeeder::class,
                ContactUsSeeder::class,
                LegalPagesSeeder::class,
            ]);
        }

        $this->call(TransfersPageSeeder::class);

        SitemapContents::forget();
        app(LandingContentCache::class)->flush('home', 'about-us', 'contact', 'privacy-policy', 'terms-and-conditions', 'settings');
    }
}
