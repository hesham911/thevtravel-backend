<?php

namespace Database\Seeders;

use App\Content\PageContentData;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\Concerns\SeedsPageContent;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/** Seeds editable translated legal drafts. Approval and indexation remain separate owner decisions. */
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
