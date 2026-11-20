<?php

namespace Database\Seeders;

use App\Content\PageContentData;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\Concerns\SeedsPageContent;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Seeds the home page's own content: its Page row, its sections (through
 * PageSectionSeeder), the transfer banner's copy and photo, and the page's
 * SEO — in the six public content languages.
 *
 * The rest of the home page is already content and is deliberately not
 * repeated here: the journeys and the destination cards are Journey and
 * Destination records, and the words around them (the hero, the featured
 * row, the "why travel with us" cards, the destinations heading) are seeded
 * by JourneysPageSeeder, which owns those four sections.
 *
 * Scoped and idempotent — see SeedsPageContent.
 */
class HomeSeeder extends Seeder
{
    use SeedsPageContent, SeedsPageMeta;

    private const PAGE_KEY = 'home';

    private const DATA_FILE = 'home';

    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), self::PAGE_KEY);

        $page = $this->pageByKey(self::PAGE_KEY);

        // The home page is served at the site root, so its public path is
        // "/" — the sitemap and the canonical URL are built from it.
        $this->seedPageMeta($page, PageContentData::page(self::DATA_FILE)['meta']);

        $this->attachPageAsset($this->pageSection($page, 'journeys_hero'), 'image', 'home-felucca.webp');

        $this->attachPageAsset($this->pageSection($page, 'transfer_banner'), 'image', 'hero-transfer-van.webp');
    }
}
