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
 * Seeds the repeatable card lists (page_section_items) for the Home page's
 * "items only" and "items + intro" sections — see
 * WebsiteContentDefinitions::home() for the scalar title/subtitle/body
 * content, which PageSectionSeeder already writes into page_sections.data.
 * The hero slider is not seeded here — it's derived live from
 * ServiceCategory (see HomeController/HeroSlideResource and the public
 * PageSectionResource). The only hero work here is migrateLegacyHeroDefaults(),
 * which converges rows seeded under an earlier hero field layout.
 *
 * Real copy transcribed from design/Home Page.png. Two spots are
 * intentionally partial, per the client's own call on the incomplete
 * Figma carousels:
 * - technology_highlights: the design carousel numbers cards 01, 02, 03...
 *   (one per Technology Solutions subservice) but only 01 (Web & Mobile
 *   Development) and 02 (Workflow Automation) are fully visible before the
 *   frame cuts off — seeding only those two rather than inventing the rest.
 * - technology_banner: the design shows a 5-slide carousel (dots + arrows)
 *   but only the active "Technology Solutions" slide is fully visible —
 *   seeding only that one slide.
 *
 * Media: every image the design shows for these sections (step
 * illustrations, payment logos, the Payment Options backdrop, the Insights
 * guide artwork, the CTA banner logo) is attached as a labelled placeholder
 * through the model's own Spatie collection — never a hard-coded URL — and
 * only while the collection is empty, so an admin upload survives a re-seed.
 */
class HomeSeeder extends Seeder
{
    use SeedsPageMeta, SeedsPlaceholderImages;

    public function run(): void
    {
        $page = Page::query()->where('key', 'home')->firstOrFail();

        $this->seedHomeMeta($page);
        $this->migrateLegacyHeroDefaults($page);
        $this->migrateLegacySubtitleDescriptions($page);
        $this->seedPartners($page);
        $this->seedTechnologyBanner($page);
        $this->seedWorkingProcess($page);
        $this->seedTechnologyHighlights($page);
        $this->seedPaymentOptions($page);
        $this->seedSectionImage($page, 'insights', 'image', 'Future-Ready Insights', 'insights-guide-placeholder.svg');
        $this->seedSectionImage($page, 'cta_banner', 'image', 'Build the future with us', 'cta-banner-placeholder.svg');
    }

    /** Page-level SEO for GET /api/public/pages/home — see SeedsPageMeta for the blank-only guard. */
    private function seedHomeMeta(Page $page): void
    {
        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'Pulvent | Technology & Digital Solutions',
                'ar' => 'Pulvent | حلول تقنية ورقمية',
            ],
            'meta_description' => [
                'en' => 'Pulvent helps businesses turn ideas into scalable digital products through technology, design, data, and digital marketing solutions.',
                'ar' => 'تساعد Pulvent الشركات على تحويل الأفكار إلى منتجات رقمية قابلة للتوسع من خلال الحلول التقنية والتصميم والبيانات والتسويق الرقمي.',
            ],
        ]);
    }

    /**
     * The hero used to seed its heading as one `title` ("Where Ideas Become
     * Digital Impact") — and, briefly, as `title_prefix` + `title` — with the
     * description paragraph in `subtitle`. The design's mapping is now
     * subtitle = "Where", title = "Ideas Become Digital Impact", body =
     * description (see WebsiteContentDefinitions::home()). A row is
     * rewritten ONLY when every affected value still equals one of those
     * earlier seeded defaults verbatim, so admin-edited copy is never
     * touched; `title_prefix` is dropped in the same pass since no
     * definition declares it any more.
     */
    private function migrateLegacyHeroDefaults(Page $page): void
    {
        $hero = PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', 'hero')
            ->first();

        if ($hero === null) {
            return;
        }

        $data = $hero->data ?? [];

        $description = [
            'en' => 'We bridge the gap between ambitious vision and technical reality through smart, scalable digital solutions built for growth.',
            'ar' => 'نحن نسد الفجوة بين الرؤية الطموحة والواقع التقني من خلال حلول رقمية ذكية وقابلة للتوسع مبنية من أجل النمو.',
        ];
        $legacyTitle = ['en' => 'Where Ideas Become Digital Impact', 'ar' => 'حيث تتحول الأفكار إلى تأثير رقمي'];
        $legacyPrefix = ['en' => 'Where', 'ar' => 'حيث'];
        $splitTitle = ['en' => 'Ideas Become Digital Impact', 'ar' => 'تتحول الأفكار إلى تأثير رقمي'];

        $subtitleIsSeededDescription = ($data['subtitle'] ?? null) == $description;
        $titleIsSeededDefault = ($data['title'] ?? null) == $legacyTitle
            || (($data['title_prefix'] ?? null) == $legacyPrefix && ($data['title'] ?? null) == $splitTitle);

        if (! $subtitleIsSeededDescription || ! $titleIsSeededDefault) {
            return;
        }

        unset($data['title_prefix']);

        $hero->data = array_merge($data, [
            'subtitle' => $legacyPrefix,
            'title' => $splitTitle,
            'body' => $description,
        ]);
        $hero->save();
    }

    /**
     * Several Home sections used to seed their description paragraph as
     * `subtitle`; the convention is now `body` (subtitle = a genuine
     * secondary heading, which on Home only the hero has). A row is
     * converged ONLY when its `subtitle` still equals the paragraph that was
     * seeded for it verbatim, so an admin-written subtitle is never
     * touched: that stale value is dropped, and `body` receives it only
     * while blank (PageSectionSeeder has usually already backfilled the same
     * default there, and an admin-edited body always wins).
     */
    private function migrateLegacySubtitleDescriptions(Page $page): void
    {
        $seededParagraphs = [
            'our_services' => [
                'en' => 'From technology and marketing to data and design, we provide the expertise your business needs to grow, adapt, and move forward.',
                'ar' => 'من التقنية والتسويق إلى البيانات والتصميم، نقدم الخبرة التي يحتاجها عملك للنمو والتكيف والمضي قدمًا.',
            ],
            'our_work' => [
                'en' => 'From technology and marketing to data and design, we provide the expertise your business needs to grow, adapt, and move forward.',
                'ar' => 'من التقنية والتسويق إلى البيانات والتصميم، نقدم الخبرة التي يحتاجها عملك للنمو والتكيف والمضي قدمًا.',
            ],
            'working_process' => [
                'en' => 'A clear, structured approach that turns your ideas into reliable digital solutions.',
                'ar' => 'منهجية واضحة ومنظمة تحوّل أفكارك إلى حلول رقمية موثوقة.',
            ],
            'technology_highlights' => [
                'en' => 'Comprehensive technology solutions designed to streamline operations, improve efficiency, and support your business growth.',
                'ar' => 'حلول تقنية شاملة مصممة لتبسيط العمليات وتحسين الكفاءة ودعم نمو أعمالك.',
            ],
            'testimonials' => [
                'en' => 'Real experiences from clients who partnered with Pulvent on their digital products and solutions.',
                'ar' => 'تجارب حقيقية من عملاء تعاونوا مع بولفنت في منتجاتهم وحلولهم الرقمية.',
            ],
        ];

        $sections = PageSection::query()
            ->where('page_id', $page->id)
            ->whereIn('section_key', array_keys($seededParagraphs))
            ->get()
            ->keyBy('section_key');

        foreach ($seededParagraphs as $sectionKey => $paragraph) {
            $section = $sections->get($sectionKey);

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
     * Client logos. The design shows real brand marks we don't have as
     * assets, so each item gets a labelled dev placeholder in its `image`
     * media collection (the same collection the inline items repeater on
     * Home → Client Logos writes to) — only while it has no logo, so an
     * admin upload is kept on re-seed.
     */
    private function seedPartners(Page $page): void
    {
        $items = $this->seedItems($page, 'partners', [
            ['title' => ['en' => 'Kanun Network', 'ar' => 'كانون نتورك']],
            ['title' => ['en' => 'EEC (Euro Executive)', 'ar' => 'EEC (يورو إكزكتيف)']],
        ]);

        $logoFiles = ['kanun-network-placeholder.svg', 'eec-placeholder.svg'];

        foreach ($items as $index => $item) {
            $this->seedPlaceholderImage($item, $item->getTranslation('title', 'en'), $logoFiles[$index]);
        }
    }

    private function seedTechnologyBanner(Page $page): void
    {
        $this->seedItems($page, 'technology_banner', [
            [
                'title' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
                'description' => [
                    'en' => 'Pulvent builds reliable digital products tailored to business needs, combining Web & Mobile Development, Workflow Automation, ERP & CRM, and Cloud & Hosting to create scalable systems that support operations and growth. Pulvent also provides Network Implementation, Systems Administration, IT Outsourcing, and VoIP Solutions to deliver a complete technology infrastructure.',
                    'ar' => 'تبني بولفنت منتجات رقمية موثوقة مصممة خصيصًا لاحتياجات الأعمال، تجمع بين تطوير الويب والموبايل، وأتمتة سير العمل، وأنظمة ERP وCRM، والحوسبة السحابية والاستضافة لإنشاء أنظمة قابلة للتوسع تدعم العمليات والنمو. كما تقدم بولفنت تنفيذ الشبكات، وإدارة الأنظمة، والاستعانة بمصادر خارجية لتقنية المعلومات، وحلول الاتصال عبر الإنترنت لتقديم بنية تحتية تقنية متكاملة.',
                ],
                'link' => '/services/technology-solutions',
            ],
        ]);
    }

    /**
     * The six process steps (tabs) from the design. Each step's structured
     * content — subtitle, intro paragraph, "During this stage, we:" label and
     * bullets — lives in the row's `data`/`description` so the frontend can
     * lay it out under the icon row. Only the first step's copy is fully
     * visible in the design; the other five carry short, clearly editable
     * defaults in the same shape so no tab renders empty. Each step also
     * gets two labelled placeholders (only while the collection is empty):
     * a small tab icon in `icon_image` and a large illustration in `image`.
     * The `icon` text slug is not used by this section — its icon is an
     * upload — so it is left null.
     */
    private function seedWorkingProcess(Page $page): void
    {
        $slugs = ['discovery', 'design', 'development', 'testing', 'launch', 'support'];

        $steps = [
            [
                'title' => ['en' => 'Discovery & Strategy', 'ar' => 'الاكتشاف والاستراتيجية'],
                'icon' => null,
                'description' => [
                    'en' => 'We start by understanding your business, goals, users, and project requirements to build a clear and effective digital strategy.',
                    'ar' => 'نبدأ بفهم أعمالك وأهدافك ومستخدميك ومتطلبات مشروعك لبناء استراتيجية رقمية واضحة وفعالة.',
                ],
                'data' => [
                    'subtitle' => ['en' => 'Understanding Your Vision', 'ar' => 'فهم رؤيتك'],
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Define project goals & requirements', 'ar' => 'تحديد أهداف ومتطلبات المشروع'],
                        ['en' => 'Research users and market needs', 'ar' => 'دراسة المستخدمين واحتياجات السوق'],
                        ['en' => 'Plan the right product strategy', 'ar' => 'التخطيط لاستراتيجية المنتج الصحيحة'],
                    ],
                ],
            ],
            [
                'title' => ['en' => 'Design & Prototyping', 'ar' => 'التصميم والنماذج الأولية'],
                'icon' => null,
                'description' => [
                    'en' => 'We turn the strategy into user flows, wireframes, and interactive prototypes so you can see and validate the experience before development starts.',
                    'ar' => 'نحوّل الاستراتيجية إلى مسارات مستخدم ومخططات ونماذج أولية تفاعلية لتتمكن من رؤية التجربة والتحقق منها قبل بدء التطوير.',
                ],
                'data' => [
                    'subtitle' => ['en' => 'Shaping the Experience', 'ar' => 'تشكيل التجربة'],
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Map user journeys and information architecture', 'ar' => 'رسم رحلات المستخدم وهيكل المعلومات'],
                        ['en' => 'Design wireframes and high-fidelity UI', 'ar' => 'تصميم المخططات والواجهات عالية الدقة'],
                        ['en' => 'Validate the prototype with your team', 'ar' => 'التحقق من النموذج الأولي مع فريقك'],
                    ],
                ],
            ],
            [
                'title' => ['en' => 'Development & Integration', 'ar' => 'التطوير والتكامل'],
                'icon' => null,
                'description' => [
                    'en' => 'Our engineers build the product on a scalable architecture and integrate it with the tools and systems your business already relies on.',
                    'ar' => 'يبني مهندسونا المنتج على بنية قابلة للتوسع ويدمجونه مع الأدوات والأنظمة التي يعتمد عليها عملك بالفعل.',
                ],
                'data' => [
                    'subtitle' => ['en' => 'Building the Solution', 'ar' => 'بناء الحل'],
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Develop the web and mobile applications', 'ar' => 'تطوير تطبيقات الويب والموبايل'],
                        ['en' => 'Integrate APIs, payments, and third-party services', 'ar' => 'دمج واجهات البرمجة والمدفوعات والخدمات الخارجية'],
                        ['en' => 'Review code for quality, security, and performance', 'ar' => 'مراجعة الكود من حيث الجودة والأمان والأداء'],
                    ],
                ],
            ],
            [
                'title' => ['en' => 'Testing & Quality Assurance', 'ar' => 'الاختبار وضمان الجودة'],
                'icon' => null,
                'description' => [
                    'en' => 'Every feature is tested across devices and scenarios so the product is stable, secure, and ready for real users.',
                    'ar' => 'يتم اختبار كل ميزة عبر الأجهزة والسيناريوهات المختلفة ليكون المنتج مستقرًا وآمنًا وجاهزًا للمستخدمين الحقيقيين.',
                ],
                'data' => [
                    'subtitle' => ['en' => 'Making It Reliable', 'ar' => 'ضمان الموثوقية'],
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Run functional, usability, and performance tests', 'ar' => 'إجراء اختبارات الوظائف وسهولة الاستخدام والأداء'],
                        ['en' => 'Fix issues before they reach your users', 'ar' => 'إصلاح المشكلات قبل أن تصل إلى المستخدمين'],
                        ['en' => 'Verify the product against the agreed requirements', 'ar' => 'التحقق من مطابقة المنتج للمتطلبات المتفق عليها'],
                    ],
                ],
            ],
            [
                'title' => ['en' => 'Launch & Deployment', 'ar' => 'الإطلاق والنشر'],
                'icon' => null,
                'description' => [
                    'en' => 'We prepare the infrastructure, publish the product, and make sure the launch runs smoothly from day one.',
                    'ar' => 'نجهّز البنية التحتية وننشر المنتج ونتأكد من أن الإطلاق يسير بسلاسة منذ اليوم الأول.',
                ],
                'data' => [
                    'subtitle' => ['en' => 'Going Live', 'ar' => 'الانطلاق'],
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Set up hosting, domains, and monitoring', 'ar' => 'إعداد الاستضافة والنطاقات والمراقبة'],
                        ['en' => 'Publish to the web and app stores', 'ar' => 'النشر على الويب ومتاجر التطبيقات'],
                        ['en' => 'Hand over documentation and training', 'ar' => 'تسليم التوثيق والتدريب'],
                    ],
                ],
            ],
            [
                'title' => ['en' => 'Support & Warranty', 'ar' => 'الدعم والضمان'],
                'icon' => null,
                'description' => [
                    'en' => 'After launch we stay with you — monitoring, maintaining, and improving the product as your business grows.',
                    'ar' => 'بعد الإطلاق نبقى معك — نراقب المنتج ونصونه ونطوره مع نمو أعمالك.',
                ],
                'data' => [
                    'subtitle' => ['en' => 'Growing Together', 'ar' => 'ننمو معًا'],
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Provide ongoing technical support', 'ar' => 'تقديم دعم تقني مستمر'],
                        ['en' => 'Apply updates, fixes, and security patches', 'ar' => 'تطبيق التحديثات والإصلاحات وتصحيحات الأمان'],
                        ['en' => 'Plan the next improvements with you', 'ar' => 'التخطيط للتحسينات القادمة معك'],
                    ],
                ],
            ],
        ];

        $items = $this->seedItems($page, 'working_process', $steps);

        foreach ($items as $index => $item) {
            $label = $item->getTranslation('title', 'en');

            $this->seedPlaceholderIcon($item, $label, "working-process-{$slugs[$index]}-icon-placeholder.svg", 'icon_image');
            $this->seedPlaceholderImage($item, $label, "working-process-{$slugs[$index]}-placeholder.svg");
        }
    }

    /**
     * Technology Solutions cards: illustration, title, intro, "During this
     * stage, we:" bullets (structured in `data`) and the per-card "Start Your
     * Project" link (the button label is the section-level `cta_text`).
     */
    private function seedTechnologyHighlights(Page $page): void
    {
        $items = $this->seedItems($page, 'technology_highlights', [
            [
                'title' => ['en' => 'Web & Mobile Development', 'ar' => 'تطوير الويب والموبايل'],
                'description' => [
                    'en' => 'Pulvent build scalable digital products using modern web and mobile technologies, delivering reliable solutions tailored for performance, usability, and growth.',
                    'ar' => 'تبني بولفنت منتجات رقمية قابلة للتوسع باستخدام أحدث تقنيات الويب والموبايل، لتقديم حلول موثوقة مصممة للأداء وسهولة الاستخدام والنمو.',
                ],
                'link' => '/contact-us',
                'data' => [
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Build responsive web portals', 'ar' => 'بناء بوابات ويب متجاوبة'],
                        ['en' => 'Develop intuitive iOS & Android applications', 'ar' => 'تطوير تطبيقات iOS و Android سهلة الاستخدام'],
                        ['en' => 'Create scalable, high-performance solutions', 'ar' => 'إنشاء حلول قابلة للتوسع وعالية الأداء'],
                    ],
                ],
            ],
            [
                'title' => ['en' => 'Workflow Automation', 'ar' => 'أتمتة سير العمل'],
                'description' => [
                    'en' => 'Pulvent simplify business processes by automating routine tasks and connecting your tools through smart workflows, reducing manual effort and improving efficiency.',
                    'ar' => 'تعمل بولفنت على تبسيط العمليات التجارية من خلال أتمتة المهام الروتينية وربط أدواتك بسير عمل ذكي، مما يقلل الجهد اليدوي ويحسّن الكفاءة.',
                ],
                'link' => '/contact-us',
                'data' => [
                    'points_label' => ['en' => 'During this stage, we:', 'ar' => 'في هذه المرحلة نقوم بـ:'],
                    'points' => [
                        ['en' => 'Automate Repetitive Business Tasks', 'ar' => 'أتمتة المهام التجارية المتكررة'],
                        ['en' => 'Connect Tools & Streamline Workflows', 'ar' => 'ربط الأدوات وتبسيط سير العمل'],
                        ['en' => 'Reduce Manual Effort & Improve Efficiency', 'ar' => 'تقليل الجهد اليدوي وتحسين الكفاءة'],
                    ],
                ],
            ],
        ]);

        $files = ['technology-web-mobile-placeholder.svg', 'technology-workflow-automation-placeholder.svg'];

        foreach ($items as $index => $item) {
            $this->seedPlaceholderImage($item, $item->getTranslation('title', 'en'), $files[$index]);
        }
    }

    /**
     * Payment method logos (one `image` per row) over the section's own
     * `background` artwork. The design uses real brand marks we don't have
     * as assets, so both get labelled placeholders — only while empty, so an
     * admin upload is kept on re-seed.
     */
    private function seedPaymentOptions(Page $page): void
    {
        $methods = [
            ['title' => ['en' => 'Visa', 'ar' => 'فيزا'], 'icon' => 'visa'],
            ['title' => ['en' => 'Mastercard', 'ar' => 'ماستركارد'], 'icon' => 'card'],
            ['title' => ['en' => 'PayPal', 'ar' => 'باي بال'], 'icon' => 'paypal'],
            ['title' => ['en' => 'Fawry', 'ar' => 'فوري'], 'icon' => 'fawry'],
            ['title' => ['en' => 'InstaPay', 'ar' => 'إنستا باي'], 'icon' => 'instapay'],
            ['title' => ['en' => 'Apple Pay', 'ar' => 'آبل باي'], 'icon' => 'apple_pay'],
            ['title' => ['en' => 'Bank Transfer', 'ar' => 'تحويل بنكي'], 'icon' => 'bank_api'],
            ['title' => ['en' => 'Cash / Wallet', 'ar' => 'نقدي / محفظة'], 'icon' => 'cash_wallet'],
        ];

        $items = $this->seedItems($page, 'payment_options', $methods);

        foreach ($items as $index => $item) {
            $this->seedPlaceholderImage($item, $item->getTranslation('title', 'en'), "payment-{$methods[$index]['icon']}-placeholder.svg");
        }

        $this->seedSectionImage($page, 'payment_options', 'background', 'Payment Options', 'payment-options-background-placeholder.svg');
    }

    /**
     * A labelled placeholder in one of the section's own media collections
     * (`background` / `image`), attached only while that collection is empty.
     */
    private function seedSectionImage(Page $page, string $sectionKey, string $collection, string $label, string $fileName): void
    {
        $section = PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();

        $this->seedPlaceholderImage($section, $label, $fileName, $collection);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<PageSectionItem> The seeded rows, in the given order.
     */
    private function seedItems(Page $page, string $sectionKey, array $items): array
    {
        $section = PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();

        $seeded = [];

        foreach ($items as $index => $item) {
            $seeded[] = PageSectionItem::updateOrCreate(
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
