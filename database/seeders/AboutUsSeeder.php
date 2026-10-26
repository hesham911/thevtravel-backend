<?php

namespace Database\Seeders;

use App\Content\PageContentData;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\Concerns\SeedsPageContent;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Seeds the public About page: its Page row, its eight sections (through
 * PageSectionSeeder, from WebsiteContentDefinitions), the cards those
 * sections list, and the page's SEO — in the five public content languages.
 *
 * The copy is the implemented frontend's own (vtravel-design/pages/
 * about.vue), read from database/data/pages/about.php; the French, German
 * and Russian wording is the frontend's existing translation table, so
 * nothing already written is re-translated, and Simplified Chinese is new.
 *
 * Scoped and idempotent: it touches only this page's rows, never truncates
 * and never calls another page's seeder. See SeedsPageContent for the
 * seed-once rules the cards and photos follow.
 *
 * Only one photo is seeded — the team photo beside "Real people. Here for
 * your journey.", which the design renders as an ordinary image. The hero
 * and the closing banner are CSS backgrounds that the design crops and
 * masks per breakpoint; their upload fields are there and an image put in
 * one overrides the built-in photo, which is why nothing is seeded into
 * them.
 */
class AboutUsSeeder extends Seeder
{
    use SeedsPageContent, SeedsPageMeta;

    private const PAGE_KEY = 'about-us';

    private const DATA_FILE = 'about';

    /** @var list<string> Sections whose content is a list of cards. */
    private const ITEM_SECTIONS = ['philosophy', 'route_horizon', 'booking_steps', 'destinations', 'values'];

    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), self::PAGE_KEY);

        $page = $this->pageByKey(self::PAGE_KEY);

        $this->seedPageMeta($page, PageContentData::page(self::DATA_FILE)['meta']);

        foreach (self::ITEM_SECTIONS as $sectionKey) {
            $this->seedSectionItems($this->pageSection($page, $sectionKey), self::DATA_FILE, $sectionKey);
        }

        $this->attachPageAsset($this->pageSection($page, 'people'), 'image', 'people-team.png');
    }
}
