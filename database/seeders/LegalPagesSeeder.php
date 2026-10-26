<?php

namespace Database\Seeders;

use App\Content\PageContentData;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\Concerns\SeedsPageContent;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Seeds the Privacy Policy and Terms & Conditions pages: their Page rows,
 * their single content section (through PageSectionSeeder) and their SEO —
 * in the five public content languages.
 *
 * Only the headings and the metadata. No approved privacy policy or terms
 * have been supplied for TheVTravel, and legal clauses are not drafted
 * here: the rich-text body and the "last updated" date are seeded empty in
 * every language, the page renders its "Content is being prepared." state
 * until approved copy is pasted into the editor, and seeding again never
 * overwrites what an administrator has written.
 *
 * Scoped and idempotent — see SeedsPageContent.
 */
class LegalPagesSeeder extends Seeder
{
    use SeedsPageContent, SeedsPageMeta;

    /** @var array<string, string> page key => key in database/data/pages/legal.php */
    private const PAGES = [
        'privacy-policy' => 'privacy',
        'terms-and-conditions' => 'terms',
    ];

    public function run(): void
    {
        $registry = app(ContentDefinitionRegistry::class);
        $sectionSeeder = app(PageSectionSeeder::class);

        foreach (self::PAGES as $pageKey => $dataKey) {
            $sectionSeeder->seedPage($registry, $pageKey);

            $this->seedPageMeta(
                $this->pageByKey($pageKey),
                PageContentData::page('legal')[$dataKey]['meta'],
            );
        }
    }
}
