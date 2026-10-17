<?php

namespace Database\Seeders;

use App\Models\Page;
use App\Models\PageSection;
use Database\Seeders\Concerns\SeedsPageMeta;
use Database\Seeders\Concerns\SeedsPlaceholderImages;
use Illuminate\Database\Seeder;

/**
 * Seeds the Services page's editorial extras — SEO meta and the "Ready to
 * Build" artwork — and converges hero rows seeded under the earlier
 * placeholder copy. See WebsiteContentDefinitions::services() for the
 * scalar title/subtitle/body content, which PageSectionSeeder already
 * writes into page_sections.data. Real copy transcribed from
 * design/Services.png. Nothing about the category cards or the services is
 * seeded here: those are the Service Categories / Services records
 * (ServicesSeeder), which the public PageSectionResource and
 * GET /api/public/services compose live.
 *
 * Re-running is safe: meta is filled per locale only while blank, the
 * legacy hero transform rewrites the row ONLY while it still holds the
 * exact placeholder copy an earlier seed wrote, and the artwork is attached
 * through the section's own Spatie `image` collection only while that
 * collection is empty — so an admin's copy or upload survives a re-seed.
 */
class ServicesPageSeeder extends Seeder
{
    use SeedsPageMeta, SeedsPlaceholderImages;

    public function run(): void
    {
        $page = Page::query()->where('key', 'services')->firstOrFail();

        $this->seedServicesMeta($page);
        $this->migrateLegacyHeroDefaults($page);
        $this->seedPlaceholderImage($this->sectionOrFail($page, 'ready_to_build'), 'Ready to Build', 'services-ready-to-build-placeholder.svg');
    }

    /** Page-level SEO for GET /api/public/pages/services — see SeedsPageMeta for the blank-only guard. */
    private function seedServicesMeta(Page $page): void
    {
        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'Services | Pulvent Technology & Digital Solutions',
                'ar' => 'الخدمات | Pulvent للحلول التقنية والرقمية',
            ],
            'meta_description' => [
                'en' => 'Explore Pulvent services across technology, digital marketing, data, business intelligence, design, and digital experience.',
                'ar' => 'اكتشف خدمات Pulvent في التقنية والتسويق الرقمي والبيانات وذكاء الأعمال والتصميم والتجارب الرقمية.',
            ],
        ]);
    }

    /**
     * The hero used to seed generic starter-kit copy ("Our Services" over a
     * "Default placeholder content…" paragraph). The design's copy is now
     * the definition's default (see WebsiteContentDefinitions::services()),
     * but PageSectionSeeder never overwrites an existing row — so a row is
     * converged here ONLY while its title AND body still equal that earlier
     * placeholder verbatim (body may also be missing, for rows seeded before
     * the hero had one). A row an admin has edited in either field is never
     * touched. The services hero never stored its paragraph in `subtitle`,
     * so unlike Home/About there is no subtitle→body transform.
     */
    private function migrateLegacyHeroDefaults(Page $page): void
    {
        $hero = $this->section($page, 'hero');

        if ($hero === null) {
            return;
        }

        $data = $hero->data ?? [];

        $legacyTitle = ['en' => 'Our Services', 'ar' => 'خدماتنا'];
        $legacyBody = [
            'en' => 'Default placeholder content describing what is offered.',
            'ar' => 'محتوى افتراضي مؤقت يصف ما يتم تقديمه.',
        ];

        $titleIsLegacyDefault = ($data['title'] ?? null) == $legacyTitle;
        $bodyIsUntouched = blank($data['body'] ?? null) || ($data['body'] ?? null) == $legacyBody;

        if (! $titleIsLegacyDefault || ! $bodyIsUntouched) {
            return;
        }

        $hero->data = array_merge($data, [
            'title' => ['en' => 'Solutions That Drive Growth.', 'ar' => 'حلول تدفع النمو.'],
            'body' => [
                'en' => 'From technology and data to design and digital marketing, we deliver integrated solutions built around your business goals.',
                'ar' => 'من التقنية والبيانات إلى التصميم والتسويق الرقمي، نقدم حلولاً متكاملة مبنية حول أهداف عملك.',
            ],
        ]);
        $hero->save();
    }

    private function section(Page $page, string $sectionKey): ?PageSection
    {
        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->first();
    }

    private function sectionOrFail(Page $page, string $sectionKey): PageSection
    {
        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }
}
