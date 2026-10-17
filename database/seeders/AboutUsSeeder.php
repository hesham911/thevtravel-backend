<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use Database\Seeders\Concerns\SeedsPageMeta;
use Database\Seeders\Concerns\SeedsPlaceholderImages;
use Illuminate\Database\Seeder;

/**
 * Seeds the repeatable card lists (page_section_items) and placeholder
 * media for the About Us page — see WebsiteContentDefinitions::aboutUs()
 * for the scalar title/subtitle/body content, which PageSectionSeeder
 * already writes into page_sections.data. Real copy transcribed from
 * design/About Us.png. The "Meet the People Behind Pulvent" slider is not
 * seeded here — its cards are the Team Members (TeamMembersSeeder), which
 * the public PageSectionResource composes into the `team` section live.
 *
 * Re-running is safe: a card row is only created while its slot (section +
 * sort_order) is empty, so admin-edited copy is never overwritten; the two
 * legacy transforms below rewrite a row ONLY while it still holds the exact
 * copy an earlier seed wrote. Media: every image the design shows (the Who
 * We Are artwork, the four "why" illustrations, the four stat icons) is
 * attached as a labelled placeholder through the model's own Spatie
 * collection — never a hard-coded URL — and only while the collection is
 * empty, so an admin upload survives a re-seed.
 */
class AboutUsSeeder extends Seeder
{
    use SeedsPageMeta, SeedsPlaceholderImages;

    public function run(): void
    {
        $page = Page::query()->where('key', 'about-us')->firstOrFail();

        $this->seedAboutMeta($page);
        $this->migrateLegacyHeroDefaults($page);
        $this->migrateLegacySubtitleDescriptions($page);
        $this->seedWhoWeAre($page);
        $this->seedWhyChooseUs($page);
        $this->seedStats($page);
    }

    /** Page-level SEO for GET /api/public/pages/about-us — see SeedsPageMeta for the blank-only guard. */
    private function seedAboutMeta(Page $page): void
    {
        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'About Pulvent | Technology, Creativity & Digital Impact',
                'ar' => 'عن Pulvent | التقنية والإبداع والتأثير الرقمي',
            ],
            'meta_description' => [
                'en' => 'Learn about Pulvent, our vision, our team, and how we combine technology, creativity, and expertise to help businesses grow and create real digital impact.',
                'ar' => 'تعرّف على Pulvent ورؤيتنا وفريقنا وكيف نجمع بين التقنية والإبداع والخبرة لمساعدة الشركات على النمو وصناعة تأثير رقمي حقيقي.',
            ],
        ]);
    }

    /**
     * The hero used to seed the two design headlines as one `title` ("Meet
     * Pulvent. Technology. Creativity. Real Impact."). The design's mapping
     * is now title = "Meet Pulvent.", subtitle = "Technology. Creativity.
     * Real Impact." (see WebsiteContentDefinitions::aboutUs()). A row is
     * split ONLY while its title still equals that earlier seeded default
     * verbatim and its subtitle is either absent or the seeded default
     * (PageSectionSeeder, which runs first, backfills the new `subtitle`
     * key with that default before this seeder sees the row), so
     * admin-edited copy is never touched.
     */
    private function migrateLegacyHeroDefaults(Page $page): void
    {
        $hero = $this->section($page, 'hero');

        if ($hero === null) {
            return;
        }

        $data = $hero->data ?? [];

        $legacyTitle = ['en' => 'Meet Pulvent. Technology. Creativity. Real Impact.', 'ar' => 'تعرّف على بولفنت. تقنية. إبداع. تأثير حقيقي.'];
        $subtitle = ['en' => 'Technology. Creativity. Real Impact.', 'ar' => 'تقنية. إبداع. تأثير حقيقي.'];

        $titleIsLegacyDefault = ($data['title'] ?? null) == $legacyTitle;
        $subtitleIsUntouched = blank($data['subtitle'] ?? null) || ($data['subtitle'] ?? null) == $subtitle;

        if (! $titleIsLegacyDefault || ! $subtitleIsUntouched) {
            return;
        }

        $hero->data = array_merge($data, [
            'title' => ['en' => 'Meet Pulvent.', 'ar' => 'تعرّف على بولفنت.'],
            'subtitle' => $subtitle,
        ]);
        $hero->save();
    }

    /**
     * "Why Choose Us" used to seed its description paragraph as `subtitle`;
     * the convention is now `body` (subtitle = a genuine secondary heading,
     * which on About Us only the hero has). Same guard as
     * HomeSeeder::migrateLegacySubtitleDescriptions(): the row is converged
     * ONLY while its `subtitle` still equals the seeded paragraph verbatim,
     * so an admin-written subtitle is never touched — that stale value is
     * dropped, and `body` receives it only while blank (PageSectionSeeder
     * has usually already backfilled the same default there, and an
     * admin-edited body always wins).
     */
    private function migrateLegacySubtitleDescriptions(Page $page): void
    {
        $seededParagraphs = [
            'why_choose_us' => [
                'en' => 'We combine technology, expertise, and a client-first mindset to deliver solutions that drive real business impact.',
                'ar' => 'نجمع بين التقنية والخبرة وعقلية تضع العميل أولاً لتقديم حلول تحقق تأثيرًا حقيقيًا في الأعمال.',
            ],
        ];

        foreach ($seededParagraphs as $sectionKey => $paragraph) {
            $section = $this->section($page, $sectionKey);

            if ($section === null) {
                continue;
            }

            $data = $section->data ?? [];

            if (($data['subtitle'] ?? null) != $paragraph) {
                continue;
            }

            unset($data['subtitle']);

            if (blank($data['body'] ?? null) || ($data['body'] ?? null) == $paragraph) {
                $data['body'] = $paragraph;
            }

            $section->data = $data;
            $section->save();
        }
    }

    /**
     * The two small cards ("Our Message" / "Our Vision") inside the section,
     * plus the large illustration/logo artwork in the section's own `image`
     * collection (the same one Website Content → About Us → Who We Are
     * uploads to).
     */
    private function seedWhoWeAre(Page $page): void
    {
        $this->seedItems($page, 'who_we_are', [
            [
                'title' => ['en' => 'Our Message', 'ar' => 'رسالتنا'],
                'description' => [
                    'en' => 'To help businesses turn ideas into meaningful digital solutions by combining technology, creativity, and expertise. We aim to deliver practical solutions that solve real challenges and create lasting value.',
                    'ar' => 'مساعدة الشركات على تحويل الأفكار إلى حلول رقمية ذات معنى من خلال الجمع بين التقنية والإبداع والخبرة. نهدف إلى تقديم حلول عملية تحل التحديات الحقيقية وتخلق قيمة دائمة.',
                ],
            ],
            [
                'title' => ['en' => 'Our Vision', 'ar' => 'رؤيتنا'],
                'description' => [
                    'en' => 'To grow into a trusted digital partner for businesses, creating innovative solutions that evolve with their needs and help them stay ready for what\'s next.',
                    'ar' => 'أن نصبح شريكًا رقميًا موثوقًا للشركات، نبتكر حلولاً تتطور مع احتياجاتها وتساعدها على الاستعداد لما هو قادم.',
                ],
            ],
        ]);

        $this->seedPlaceholderImage($this->sectionOrFail($page, 'who_we_are'), 'Who are we?', 'about-who-we-are-placeholder.svg');
    }

    /** The four "why" cards: illustration (`image` media), title and description. */
    private function seedWhyChooseUs(Page $page): void
    {
        $slugs = ['business-focused', 'end-to-end', 'reliable-technology', 'long-term-partnership'];

        $items = $this->seedItems($page, 'why_choose_us', [
            [
                'title' => ['en' => 'Business-Focused', 'ar' => 'التركيز على الأعمال'],
                'description' => [
                    'en' => 'We start by understanding your business goals and challenges to build solutions that create real, measurable impact.',
                    'ar' => 'نبدأ بفهم أهداف وتحديات عملك لبناء حلول تحقق تأثيرًا حقيقيًا وقابلاً للقياس.',
                ],
            ],
            [
                'title' => ['en' => 'End-to-End Solutions', 'ar' => 'حلول متكاملة من البداية للنهاية'],
                'description' => [
                    'en' => 'From strategy and planning to development, deployment, and support we handle it all so you can focus on growth.',
                    'ar' => 'من الاستراتيجية والتخطيط إلى التطوير والنشر والدعم، نتولى كل شيء لتتفرغ أنت للنمو.',
                ],
            ],
            [
                'title' => ['en' => 'Reliable Technology', 'ar' => 'تقنية موثوقة'],
                'description' => [
                    'en' => 'We build secure, scalable solutions designed for performance, reliability, and long-term growth.',
                    'ar' => 'نبني حلولاً آمنة وقابلة للتوسع مصممة للأداء والموثوقية والنمو على المدى الطويل.',
                ],
            ],
            [
                'title' => ['en' => 'Long-Term Partnership', 'ar' => 'شراكة طويلة الأمد'],
                'description' => [
                    'en' => 'We believe in building lasting relationships based on trust, transparency, and shared success.',
                    'ar' => 'نؤمن ببناء علاقات دائمة قائمة على الثقة والشفافية والنجاح المشترك.',
                ],
            ],
        ]);

        foreach ($items as $index => $item) {
            $this->seedPlaceholderImage($item, $item->getTranslation('title', 'en'), "about-why-{$slugs[$index]}-placeholder.svg");
        }
    }

    /**
     * The four stat cards. Each row's figure ("150+") is the bilingual
     * `data.value` (ContentItemFields::VALUE), its label ("Projects
     * Delivered") the row `title`, and its icon an upload in the row's own
     * `icon_image` collection — the `icon` text slug is not used by this
     * section, so it is left null. Rows seeded under the earlier layout
     * (figure in `title`, label in `description`, a text `icon` slug) are
     * converged by migrateLegacyStat() before anything is created.
     */
    private function seedStats(Page $page): void
    {
        $stats = [
            ['slug' => 'projects', 'value' => ['en' => '150+', 'ar' => '+150'], 'label' => ['en' => 'Projects Delivered', 'ar' => 'مشروع تم تسليمه']],
            ['slug' => 'countries', 'value' => ['en' => '25+', 'ar' => '+25'], 'label' => ['en' => 'Countries Served', 'ar' => 'دولة نخدمها']],
            ['slug' => 'satisfaction', 'value' => ['en' => '98%', 'ar' => '98%'], 'label' => ['en' => 'Client Satisfaction', 'ar' => 'رضا العملاء']],
            ['slug' => 'growth', 'value' => ['en' => '8+', 'ar' => '+8'], 'label' => ['en' => 'Month Growing', 'ar' => 'شهر من النمو']],
        ];

        $section = $this->sectionOrFail($page, 'stats');

        foreach ($stats as $index => $stat) {
            $this->migrateLegacyStat($section, $index + 1, $stat);
        }

        $items = $this->seedItems($page, 'stats', array_map(fn (array $stat): array => [
            'title' => $stat['label'],
            'description' => null,
            'icon' => null,
            'data' => ['value' => $stat['value']],
        ], $stats));

        foreach ($items as $index => $item) {
            $this->seedPlaceholderIcon($item, $item->getTranslation('title', 'en'), "about-stat-{$stats[$index]['slug']}-icon-placeholder.svg", 'icon_image');
        }
    }

    /**
     * A stat row still in the original seeded layout — `title` = the figure,
     * `description` = the label, `icon` = the text slug — is moved to the
     * structured shape (label in `title`, figure in `data.value`, icon slug
     * cleared for the upload). Guarded on every legacy value matching the
     * seed verbatim, so a row the admin has edited is left exactly as it is.
     *
     * @param  array{slug: string, value: array<string, string>, label: array<string, string>}  $stat
     */
    private function migrateLegacyStat(PageSection $section, int $sortOrder, array $stat): void
    {
        $item = PageSectionItem::query()
            ->where('page_section_id', $section->id)
            ->where('sort_order', $sortOrder)
            ->first();

        if ($item === null || filled($item->data['value'] ?? null)) {
            return;
        }

        $isSeededLegacy = $item->getTranslations('title') == $stat['value']
            && $item->getTranslations('description') == $stat['label']
            && in_array($item->icon, [$stat['slug'], null], true);

        if (! $isSeededLegacy) {
            return;
        }

        $item->title = $stat['label'];
        $item->forgetTranslations('description', asNull: true);
        $item->icon = null;
        $item->data = array_merge($item->data ?? [], ['value' => $stat['value']]);
        $item->save();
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

    /**
     * Creates each card in its slot (section + sort_order) only while that
     * slot is empty — an existing row, seeded or admin-edited, is returned
     * untouched.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<PageSectionItem> The rows in the given order.
     */
    private function seedItems(Page $page, string $sectionKey, array $items): array
    {
        $section = $this->sectionOrFail($page, $sectionKey);

        $seeded = [];

        foreach ($items as $index => $item) {
            $seeded[] = PageSectionItem::firstOrCreate(
                ['page_section_id' => $section->id, 'sort_order' => $index + 1],
                array_merge($item, [
                    'page_section_id' => $section->id,
                    'sort_order' => $index + 1,
                    'status' => ContentStatus::Published,
                ])
            );
        }

        return $seeded;
    }
}
