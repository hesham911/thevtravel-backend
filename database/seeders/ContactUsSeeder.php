<?php

namespace Database\Seeders;

use App\Content\PageContentData;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\Concerns\SeedsPageContent;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Seeds the public Contact page: its Page row, its seven sections (through
 * PageSectionSeeder, from WebsiteContentDefinitions), the three contact
 * channels, the three request paths, the five questions the page answers,
 * and the page's SEO — in the five public content languages.
 *
 * The copy is the implemented frontend's own (vtravel-design/pages/
 * contact.vue), read from database/data/pages/contact.php.
 *
 * Nothing about the message form is seeded. Its labels are interface text
 * and submitting it is not part of this content model; the page keeps the
 * behaviour the frontend already gives it.
 *
 * The WhatsApp channel's link is deliberately left empty: the WhatsApp
 * address lives in Settings → Social, and the card reads it from there, so
 * there is never a second copy of the number to keep in step.
 *
 * Scoped and idempotent — see SeedsPageContent.
 */
class ContactUsSeeder extends Seeder
{
    use SeedsPageContent, SeedsPageMeta;

    private const PAGE_KEY = 'contact-us';

    private const DATA_FILE = 'contact';

    /** @var list<string> Sections whose content is a list of cards. */
    private const ITEM_SECTIONS = ['methods', 'paths', 'faq'];

    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), self::PAGE_KEY);

        $page = $this->pageByKey(self::PAGE_KEY);

        $this->seedPageMeta($page, PageContentData::page(self::DATA_FILE)['meta']);

        foreach (self::ITEM_SECTIONS as $sectionKey) {
            $this->seedSectionItems($this->pageSection($page, $sectionKey), self::DATA_FILE, $sectionKey);
        }
    }
}
