<?php

namespace Database\Seeders;

use App\Models\Page;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Page-level SEO defaults for the single Jobs listing page (GET /api/jobs).
 * The hero title/body are seeded by PageSectionSeeder from
 * WebsiteContentDefinitions::jobs(); this only fills the pages row's
 * meta_title/meta_description while blank, so admin edits survive reseeding.
 * Individual JobPosting rows are never touched here.
 */
class JobsPageSeeder extends Seeder
{
    use SeedsPageMeta;

    public function run(): void
    {
        $page = Page::query()->where('key', 'jobs')->firstOrFail();

        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'Careers | Join the Pulvent Team',
                'ar' => 'الوظائف | انضم إلى فريق Pulvent',
            ],
            'meta_description' => [
                'en' => 'Explore open roles at Pulvent across design, engineering, marketing and data, and apply to join our team.',
                'ar' => 'استكشف الوظائف المتاحة في Pulvent في التصميم والهندسة والتسويق والبيانات وقدّم للانضمام إلى فريقنا.',
            ],
        ]);
    }
}
