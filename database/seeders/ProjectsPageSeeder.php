<?php

namespace Database\Seeders;

use App\Models\Page;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

class ProjectsPageSeeder extends Seeder
{
    use SeedsPageMeta;

    public function run(): void
    {
        $page = Page::query()->where('key', 'projects')->firstOrFail();

        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'Projects | Pulvent Digital Work',
                'ar' => 'المشاريع | أعمال Pulvent الرقمية',
            ],
            'meta_description' => [
                'en' => 'Explore Pulvent projects across technology, marketing, data, design, and digital experiences.',
                'ar' => 'اكتشف مشاريع Pulvent في التقنية والتسويق والبيانات والتصميم والتجارب الرقمية.',
            ],
        ]);
    }
}
