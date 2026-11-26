<?php

namespace Database\Seeders;

use App\Content\PageContentData;
use App\Models\Page;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Illuminate\Database\Seeder;

class TransfersPageSeeder extends Seeder
{
    /** Fill missing metadata without filtering out deliberately cleared translations. */
    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), 'transfers');

        $page = Page::query()->where('key', 'transfers')->firstOrFail();

        foreach (PageContentData::page('transfers')['meta'] as $attribute => $defaults) {
            $existing = json_decode($page->getRawOriginal($attribute) ?? '{}', true, flags: JSON_THROW_ON_ERROR);

            $page->setRawAttributes([
                ...$page->getAttributes(),
                $attribute => json_encode($existing + $defaults, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }

        $page->save();
    }
}
