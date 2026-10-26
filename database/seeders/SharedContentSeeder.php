<?php

namespace Database\Seeders;

use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\Concerns\SeedsPageContent;
use Illuminate\Database\Seeder;

/**
 * Seeds the header and footer every page shares: the `shared` Page row, its
 * six sections (through PageSectionSeeder, from WebsiteContentDefinitions)
 * and the footer's four link columns — in the five public content
 * languages.
 *
 * The copy is the implemented frontend's own
 * (vtravel-design/components/SiteHeader.vue and SiteFooter.vue), read from
 * database/data/pages/shared.php.
 *
 * No SEO is seeded: `shared` is not a page a visitor can open, it is the
 * chrome drawn around every page, so it has no public path and nothing to
 * put in a sitemap.
 *
 * The logos, the contact addresses and the social links are Settings rows
 * rather than sections — see SiteSettingsSeeder — and the public API serves
 * them alongside these sections so the frontend fetches the whole chrome in
 * one request.
 *
 * Scoped and idempotent — see SeedsPageContent.
 */
class SharedContentSeeder extends Seeder
{
    use SeedsPageContent;

    private const PAGE_KEY = 'shared';

    private const DATA_FILE = 'shared';

    /** @var list<string> The footer's link columns, each an ordered list of rows. */
    private const COLUMNS = ['footer_journeys', 'footer_transfers', 'footer_company', 'footer_help'];

    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), self::PAGE_KEY);

        $page = $this->pageByKey(self::PAGE_KEY);

        foreach (self::COLUMNS as $sectionKey) {
            $this->seedSectionItems($this->pageSection($page, $sectionKey), self::DATA_FILE, $sectionKey);
        }
    }
}
