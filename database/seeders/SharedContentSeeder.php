<?php

namespace Database\Seeders;

use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\Concerns\SeedsPageContent;
use Illuminate\Database\Seeder;

/**
 * Seeds the header and footer every page shares: the `shared` Page row, its
 * eight sections (through PageSectionSeeder, from WebsiteContentDefinitions),
 * the header's navigation labels and the footer's four link columns — in the
 * five public content languages.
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

    /**
     * Every section whose content is an ordered list of rows: the header's
     * navigation labels and the footer's four link columns. Seeded through
     * the same scoped, idempotent import — a row an administrator has
     * edited, reordered or removed is never recreated.
     *
     * @var list<string>
     */
    private const ITEM_SECTIONS = ['header_nav', 'footer_journeys', 'footer_transfers', 'footer_company', 'footer_help'];

    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), self::PAGE_KEY);

        $page = $this->pageByKey(self::PAGE_KEY);

        foreach (self::ITEM_SECTIONS as $sectionKey) {
            $this->seedSectionItems($this->pageSection($page, $sectionKey), self::DATA_FILE, $sectionKey);
        }
    }
}
