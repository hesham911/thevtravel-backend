<?php

namespace App\Content;

use App\Support\Content\Definitions\ContentItemDefinition;
use App\Support\Content\Definitions\ContentItemFields;
use App\Support\Content\Definitions\ContentSectionDefinition;
use App\Support\Content\Definitions\PageContentDefinition;
use App\Support\Content\Enums\ContentInputType;

/**
 * Starter Website Content structure. This class is the only place that
 * should know the concrete page/section/item shape for this starter — it
 * must never be imported by the generic Support\Content core, and it must
 * never reference product-specific business models. It only describes
 * structure and neutral placeholder copy for the Website Content feature;
 * a real product is expected to replace this copy via the Website Content
 * editor (or by extending this class) before launch.
 *
 * `default_data` on each section is the entire JSON payload written into
 * page_sections.data for a newly created row — including title/subtitle/
 * body, which moved out of their legacy root columns in Phase 3F. The
 * legacy title/subtitle/body columns still exist on the table (for
 * rollback/transition) but are no longer written by the seeder for new
 * rows; PageSectionResource and the public API both read/write
 * title/subtitle/body exclusively through `data` now.
 *
 * @return list<PageContentDefinition>
 */
class WebsiteContentDefinitions
{
    /** @return list<PageContentDefinition> */
    public static function all(): array
    {
        return [
            self::home(),
            self::aboutUs(),
            self::services(),
            self::projects(),
            self::jobs(),
            self::privacyPolicy(),
            self::termsAndConditions(),
            self::contactUs(),
            self::bookingCall(),
        ];
    }

    /**
     * Real Pulvent copy transcribed from design/Home Page.png. Repeated
     * lists (client logos, working-process steps, technology highlight
     * cards, payment method icons) live in `page_section_items` rows
     * against the matching section below — see PageSectionItem and the
     * "landing" API build plan for why (repeaters can't give each row its
     * own image). `partners`, `working_process`, `technology_highlights`,
     * and `payment_options` therefore only declare their heading fields
     * here; their real content is the `section_items` list, which
     * PageSectionResource renders as an inline repeater on the section's
     * own edit form (see SectionItemsRepeater).
     *
     * Three sections are views over business modules instead, so nothing is
     * duplicated into the CMS: the hero slider and "Our Services" cards come
     * from the real Service Categories (HeroSlideResource /
     * ServiceCategoryCardResource), "Our Work" cards from the featured
     * Projects (ProjectResource) and "Client Reviews" cards from the
     * published Testimonials (TestimonialResource) — see the public
     * PageSectionResource::items(). "Get In Touch" likewise composes its
     * contact details from Site Settings + the Contact Us page.
     *
     * Field semantics: `title` is the heading, `body` the descriptive
     * paragraph under it, and `subtitle` is reserved for a genuine secondary
     * heading/eyebrow — on Home only the hero has one ("Where"). Sections
     * that used to keep their paragraph in `subtitle` are converged by
     * HomeSeeder::migrateLegacySubtitleDescriptions().
     */
    private static function home(): PageContentDefinition
    {
        return PageContentDefinition::make('home', 'Home', 'الرئيسية', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                // The design renders the heading as two differently-styled
                // pieces, mapped onto the standard section fields: `subtitle`
                // is the small lead-in ("Where"), `title` the big heading
                // ("Ideas Become Digital Impact") and `body` the description
                // paragraph. The hero's `items` are NOT page_section_items —
                // the public PageSectionResource fills them from the published
                // Service Categories (see HeroSlideResource).
                'items' => [
                    self::subtitle(1),
                    self::title(2),
                    self::body(3),
                    ContentItemDefinition::make([
                        'key' => 'stat_clients_text',
                        'type' => ContentInputType::ShortText,
                        'label_en' => 'Stat Badge 1 (e.g. "100+ Clients")',
                        'label_ar' => 'شارة الإحصائية 1 (مثال "+100 عميل")',
                        'translatable' => true,
                        'sort_order' => 4,
                    ]),
                    ContentItemDefinition::make([
                        'key' => 'stat_projects_text',
                        'type' => ContentInputType::ShortText,
                        'label_en' => 'Stat Badge 2 (e.g. "50+ Projects")',
                        'label_ar' => 'شارة الإحصائية 2 (مثال "+50 مشروع")',
                        'translatable' => true,
                        'sort_order' => 5,
                    ]),
                    ContentItemDefinition::make([
                        'key' => 'primary_cta_text',
                        'type' => ContentInputType::ShortText,
                        'label_en' => 'Primary CTA Text',
                        'label_ar' => 'نص الزر الأساسي',
                        'translatable' => true,
                        'sort_order' => 6,
                    ]),
                    ContentItemDefinition::make([
                        'key' => 'secondary_cta_text',
                        'type' => ContentInputType::ShortText,
                        'label_en' => 'Secondary CTA Text',
                        'label_ar' => 'نص الزر الثانوي',
                        'translatable' => true,
                        'sort_order' => 7,
                    ]),
                ],
                'default_data' => [
                    'subtitle' => ['en' => 'Where', 'ar' => 'حيث'],
                    'title' => ['en' => 'Ideas Become Digital Impact', 'ar' => 'تتحول الأفكار إلى تأثير رقمي'],
                    'body' => [
                        'en' => 'We bridge the gap between ambitious vision and technical reality through smart, scalable digital solutions built for growth.',
                        'ar' => 'نحن نسد الفجوة بين الرؤية الطموحة والواقع التقني من خلال حلول رقمية ذكية وقابلة للتوسع مبنية من أجل النمو.',
                    ],
                    'stat_clients_text' => ['en' => '100+ Clients', 'ar' => '+100 عميل'],
                    'stat_projects_text' => ['en' => '50+ Projects', 'ar' => '+50 مشروع'],
                    'primary_cta_text' => ['en' => "Let's Build", 'ar' => 'لنبدأ البناء'],
                    'secondary_cta_text' => ['en' => 'Our Service', 'ar' => 'خدماتنا'],
                ],
            ]),
            // Heading + description paragraph (`body`). The service cards
            // under it are NOT page_section_items — the public
            // PageSectionResource fills this section's `items` from the
            // published Service Categories and their published Services
            // (see ServiceCategoryCardResource), so the admin manages the
            // cards in Service Categories / Services, never here.
            ContentSectionDefinition::make([
                'section_key' => 'our_services',
                'label_en' => 'Our Services (Intro)',
                'label_ar' => 'خدماتنا (المقدمة)',
                'sort_order' => 3,
                'items' => [
                    self::title(1),
                    self::body(2),
                ],
                'default_data' => [
                    'title' => ['en' => 'Our Services', 'ar' => 'خدماتنا'],
                    'body' => [
                        'en' => 'From technology and marketing to data and design, we provide the expertise your business needs to grow, adapt, and move forward.',
                        'ar' => 'من التقنية والتسويق إلى البيانات والتصميم، نقدم الخبرة التي يحتاجها عملك للنمو والتكيف والمضي قدمًا.',
                    ],
                ],
            ]),
            // Sits directly under the hero in the design (the client-logo
            // strip), before "Our Services".
            self::itemsOnlySection('partners', 'Client Logos', 'شعارات العملاء', 2, 'Client Logos'),
            // The design shows this as a multi-slide carousel (5 dots + prev/
            // next arrows), not a single static banner — its real content
            // therefore lives in page_section_items (one row per slide), same
            // as partners/working_process/technology_highlights/
            // payment_options. Only the "Technology Solutions" slide is fully
            // visible in the design; see HomeSeeder for why the rest aren't
            // invented. Each slide carries two independent uploads: the small
            // foreground visual (`image`) and the large slide background
            // (`background_image`, ContentItemFields::BACKGROUND_IMAGE).
            self::itemsOnlySection('technology_banner', 'Technology Banner (Slides)', 'بانر الحلول التقنية (الشرائح)', 4, 'Technology Banner', [ContentItemFields::BACKGROUND_IMAGE]),
            // Heading + description + the "Explore More" CTA under the
            // project cards. The cards themselves are NOT page_section_items —
            // the public PageSectionResource fills this section's `items` from
            // the published Projects flagged "featured" in the Projects
            // dashboard (up to 4, in sort order), so the admin picks what
            // shows on Home from Projects, never here.
            ContentSectionDefinition::make([
                'section_key' => 'our_work',
                'label_en' => 'Our Work (Intro)',
                'label_ar' => 'أعمالنا (المقدمة)',
                'sort_order' => 5,
                'items' => [
                    self::title(1),
                    self::body(2),
                    self::ctaText(3),
                    self::ctaUrl(4, 'e.g. /projects — the full Projects page the "Explore More" button opens.', 'مثال /projects — صفحة المشاريع الكاملة التي يفتحها زر "استكشف المزيد".'),
                ],
                'default_data' => [
                    'title' => ['en' => 'Our Work', 'ar' => 'أعمالنا'],
                    'body' => [
                        'en' => 'From technology and marketing to data and design, we provide the expertise your business needs to grow, adapt, and move forward.',
                        'ar' => 'من التقنية والتسويق إلى البيانات والتصميم، نقدم الخبرة التي يحتاجها عملك للنمو والتكيف والمضي قدمًا.',
                    ],
                    'cta_text' => ['en' => 'Explore More', 'ar' => 'استكشف المزيد'],
                    'cta_url' => '/projects',
                ],
            ]),
            // Each step row carries, on top of the generic title/image, a
            // `subtitle`, a bullet-list label and the bullets themselves in its
            // `data` JSON (ContentItemFields), plus two separate uploads: the
            // small clickable tab icon (`icon_image` media, with its
            // active/selected state in `icon_image_active`) and the large
            // content illustration (`image` media) — the frontend shows the
            // clicked step's content under the row of icons.
            ContentSectionDefinition::make([
                'section_key' => 'working_process',
                'section_items' => true,
                'item_fields' => [ContentItemFields::SUBTITLE, ContentItemFields::POINTS, ContentItemFields::ICON_IMAGE, ContentItemFields::ICON_IMAGE_ACTIVE],
                'label_en' => 'Our Working Process',
                'label_ar' => 'آلية عملنا',
                'sort_order' => 6,
                'items' => [
                    self::title(1),
                    self::body(2),
                ],
                'default_data' => [
                    'title' => ['en' => 'Our Working Process', 'ar' => 'آلية عملنا'],
                    'body' => [
                        'en' => 'A clear, structured approach that turns your ideas into reliable digital solutions.',
                        'ar' => 'منهجية واضحة ومنظمة تحوّل أفكارك إلى حلول رقمية موثوقة.',
                    ],
                ],
            ]),
            // Each card row: image, title, description, "During this stage,
            // we:" bullets (ContentItemFields::POINTS in the row's `data`) and
            // a `link` for the per-card "Start Your Project" button, whose
            // label is the section-level `cta_text`.
            ContentSectionDefinition::make([
                'section_key' => 'technology_highlights',
                'section_items' => true,
                'item_fields' => [ContentItemFields::POINTS],
                'label_en' => 'Technology Solutions Highlights',
                'label_ar' => 'أبرز الحلول التقنية',
                'sort_order' => 7,
                'items' => [
                    self::title(1),
                    self::body(2),
                    self::ctaText(3),
                ],
                'default_data' => [
                    'title' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
                    'body' => [
                        'en' => 'Comprehensive technology solutions designed to streamline operations, improve efficiency, and support your business growth.',
                        'ar' => 'حلول تقنية شاملة مصممة لتبسيط العمليات وتحسين الكفاءة ودعم نمو أعمالك.',
                    ],
                    'cta_text' => ['en' => 'Start Your Project', 'ar' => 'ابدأ مشروعك'],
                ],
            ]),
            // The section's own `background` media is the full-bleed backdrop
            // (the torn-paper/card artwork); each payment method row carries
            // its logo in its own `image` collection.
            ContentSectionDefinition::make([
                'section_key' => 'payment_options',
                'section_items' => true,
                'label_en' => 'Payment Options',
                'label_ar' => 'طرق الدفع',
                'sort_order' => 8,
                'items' => [
                    self::title(1),
                    self::body(2),
                    self::backgroundImage(3),
                ],
                'default_data' => [
                    'title' => ['en' => 'Payment Options', 'ar' => 'طرق الدفع'],
                    'body' => [
                        'en' => 'Choose the payment method that works best for you. We offer secure and convenient payment options to make every transaction simple and hassle-free.',
                        'ar' => 'اختر طريقة الدفع الأنسب لك. نوفر خيارات دفع آمنة ومريحة تجعل كل عملية بسيطة وخالية من التعقيد.',
                    ],
                ],
            ]),
            // Title, description, an optional second paragraph (`sub_body`,
            // rendered under `body`), the guide artwork (`image` media) and
            // the label of the email-capture button next to the newsletter
            // input. `sub_body` has no default on purpose: rows seeded before
            // it existed keep their data untouched and the public API serves
            // it as null until an admin fills it in.
            ContentSectionDefinition::make([
                'section_key' => 'insights',
                'label_en' => 'Future-Ready Insights',
                'label_ar' => 'رؤى المستقبل',
                'sort_order' => 9,
                'items' => [
                    self::title(1),
                    self::body(2),
                    ContentItemDefinition::make([
                        'key' => 'sub_body',
                        'type' => ContentInputType::LongText,
                        'label_en' => 'Sub Description',
                        'label_ar' => 'الوصف الفرعي',
                        'help_en' => 'Additional description displayed below the main body in the Future-Ready Insights section.',
                        'help_ar' => 'وصف إضافي يظهر أسفل الوصف الرئيسي في قسم Future-Ready Insights.',
                        'translatable' => true,
                        'sort_order' => 3,
                    ]),
                    self::image(4),
                    self::ctaText(5),
                ],
                'default_data' => [
                    'title' => ['en' => 'Future-Ready Insights', 'ar' => 'رؤى المستقبل'],
                    'body' => [
                        'en' => 'Download our latest insights on the digital trends, technologies, and strategies shaping the future of business.',
                        'ar' => 'حمّل أحدث رؤانا حول الاتجاهات والتقنيات والاستراتيجيات الرقمية التي تشكل مستقبل الأعمال.',
                    ],
                    'cta_text' => ['en' => 'Get the Guide', 'ar' => 'احصل على الدليل'],
                ],
            ]),
            // "Client Reviews". Heading + description only — the review cards
            // are NOT page_section_items: the public PageSectionResource fills
            // this section's `items` from the published Testimonials (see
            // TestimonialResource), so the admin manages the cards in
            // Testimonials, never here.
            ContentSectionDefinition::make([
                'section_key' => 'testimonials',
                'label_en' => 'Client Reviews',
                'label_ar' => 'آراء العملاء',
                'sort_order' => 10,
                'items' => [
                    self::title(1),
                    self::body(2),
                ],
                'default_data' => [
                    'title' => ['en' => 'Client Reviews', 'ar' => 'آراء العملاء'],
                    'body' => [
                        'en' => 'Real experiences from clients who partnered with Pulvent on their digital products and solutions.',
                        'ar' => 'تجارب حقيقية من عملاء تعاونوا مع بولفنت في منتجاتهم وحلولهم الرقمية.',
                    ],
                ],
            ]),
            // The contact card over the map near the bottom of Home. The
            // section itself holds only the editorial copy (title + button
            // label); the phone/email/address and the map pin are composed
            // into `data` by the public PageSectionResource from their single
            // source of truth — Site Settings (contact group) and the Contact
            // Us page's `content` section (latitude/longitude) — so Home and
            // the Contact page can never disagree.
            ContentSectionDefinition::make([
                'section_key' => 'get_in_touch',
                'label_en' => 'Get In Touch',
                'label_ar' => 'تواصل معنا',
                'sort_order' => 11,
                'items' => [
                    self::title(1),
                    self::ctaText(2),
                    self::ctaUrl(3, 'e.g. /contact-us — the page the "Contact Us" button opens.', 'مثال /contact-us — الصفحة التي يفتحها زر "اتصل بنا".'),
                ],
                'default_data' => [
                    'title' => ['en' => 'Get In Touch', 'ar' => 'تواصل معنا'],
                    'cta_text' => ['en' => 'Contact Us', 'ar' => 'اتصل بنا'],
                    'cta_url' => '/contact-us',
                ],
            ]),
            // "Build the future with us." — title, description, the logo
            // artwork on the right (`image` media) and the careers button.
            ContentSectionDefinition::make([
                'section_key' => 'cta_banner',
                'label_en' => 'Build the future with us (CTA Banner)',
                'label_ar' => 'ابنِ المستقبل معنا (بانر الدعوة)',
                'sort_order' => 12,
                'items' => [
                    self::title(1),
                    self::body(2),
                    self::image(3),
                    self::ctaText(4),
                    self::ctaUrl(5, 'e.g. /careers — the page the button opens.', 'مثال /careers — الصفحة التي يفتحها الزر.'),
                ],
                'default_data' => [
                    'title' => ['en' => 'Build the future with us.', 'ar' => 'ابنِ المستقبل معنا.'],
                    'body' => [
                        'en' => 'Join a team of passionate designers, developers, and problem-solvers creating digital experiences that make a real impact.',
                        'ar' => 'انضم إلى فريق من المصممين والمطورين ومحللي المشكلات الشغوفين الذين يصنعون تجارب رقمية ذات تأثير حقيقي.',
                    ],
                    'cta_text' => ['en' => 'Explore Careers', 'ar' => 'تصفح الوظائف'],
                    'cta_url' => '/careers',
                ],
            ]),
            // Page-level `content` for GET /api/public/pages/home — PageResource
            // reads a page's body from its published `content` section, which
            // the section-driven Home never had (so `content` came back null).
            // Body only: the page title stays the page label, and Home's SEO
            // meta lives on the pages row (Website Content → Page Settings),
            // seeded by HomeSeeder. Sorted last so the design sections keep
            // their positions in `sections[]`.
            ContentSectionDefinition::make([
                'section_key' => 'content',
                'label_en' => 'Page Intro (SEO Content)',
                'label_ar' => 'مقدمة الصفحة (محتوى SEO)',
                'sort_order' => 13,
                'items' => [
                    self::body(1),
                ],
                'default_data' => [
                    'body' => [
                        'en' => 'Pulvent delivers technology and digital solutions that turn ambitious ideas into scalable digital impact.',
                        'ar' => 'تقدم Pulvent حلولًا تقنية ورقمية تحول الأفكار الطموحة إلى تأثير رقمي قابل للنمو.',
                    ],
                ],
            ]),
        ]);
    }

    /**
     * Real Pulvent copy transcribed from design/About Us.png. Same field
     * semantics as Home: `title` is the heading, `body` the descriptive
     * paragraph, `subtitle` only a genuine second headline — which on this
     * page only the hero has ("Technology. Creativity. Real Impact."). The
     * repeated cards (Message/Vision, the four "why" cards, the four stat
     * cards) are page_section_items rows seeded by AboutUsSeeder; the team
     * slider is NOT — its cards are the published Team Members (see the
     * public PageSectionResource::items()). Rows seeded under the earlier
     * layouts (one-line hero title, why_choose_us paragraph in `subtitle`,
     * stat value in `title`) are converged by AboutUsSeeder.
     */
    private static function aboutUs(): PageContentDefinition
    {
        return PageContentDefinition::make('about-us', 'About Us', 'من نحن', [
            self::heroSection(1, [
                'title' => ['en' => 'Meet Pulvent.', 'ar' => 'تعرّف على بولفنت.'],
                'subtitle' => ['en' => 'Technology. Creativity. Real Impact.', 'ar' => 'تقنية. إبداع. تأثير حقيقي.'],
                'body' => [
                    'en' => 'We bring technology, creativity, and expertise together to help businesses solve challenges, grow, and move forward.',
                    'ar' => 'نجمع بين التقنية والإبداع والخبرة لمساعدة الشركات على حل التحديات والنمو والمضي قدمًا.',
                ],
            ], withSubtitle: true),
            // Heading, paragraph and the large illustration/logo artwork on
            // the left (`image` media). "Our Message" and "Our Vision" render
            // as two small cards inside this section in the design — modeled
            // as page_section_items rather than two separate top-level
            // sections (see AboutUsSeeder).
            ContentSectionDefinition::make([
                'section_key' => 'who_we_are',
                'section_items' => true,
                'label_en' => 'Who We Are',
                'label_ar' => 'من نحن',
                'sort_order' => 2,
                'items' => [
                    self::title(1),
                    self::body(2),
                    self::image(3),
                ],
                'default_data' => [
                    'title' => ['en' => 'Who are we?', 'ar' => 'من نحن؟'],
                    'body' => [
                        'en' => 'Turning Challenges Into Digital Solutions. Pulvent is a team of creators, strategists, and technologists focused on solving real business challenges through technology and digital innovation. From software and IT solutions to design, marketing, analytics, and consulting, we bring the right expertise together to help businesses grow, adapt, and move forward.',
                        'ar' => 'نحوّل التحديات إلى حلول رقمية. بولفنت فريق من المبدعين والاستراتيجيين والتقنيين يركز على حل تحديات الأعمال الحقيقية من خلال التقنية والابتكار الرقمي. من حلول البرمجيات وتقنية المعلومات إلى التصميم والتسويق والتحليلات والاستشارات، نجمع الخبرات المناسبة لمساعدة الشركات على النمو والتكيف والمضي قدمًا.',
                    ],
                ],
            ]),
            // Heading + paragraph, then a repeatable list of cards (image,
            // title, description — each row's own `image` media) and the
            // "Let's Build Together" button label under them.
            ContentSectionDefinition::make([
                'section_key' => 'why_choose_us',
                'section_items' => true,
                'label_en' => 'Why Choose Us',
                'label_ar' => 'لماذا يختاروننا',
                'sort_order' => 3,
                'items' => [
                    self::title(1),
                    self::body(2),
                    self::ctaText(3),
                ],
                'default_data' => [
                    'title' => ['en' => 'Why Businesses Choose Pulvent', 'ar' => 'لماذا تختار الشركات بولفنت'],
                    'body' => [
                        'en' => 'We combine technology, expertise, and a client-first mindset to deliver solutions that drive real business impact.',
                        'ar' => 'نجمع بين التقنية والخبرة وعقلية تضع العميل أولاً لتقديم حلول تحقق تأثيرًا حقيقيًا في الأعمال.',
                    ],
                    'cta_text' => ['en' => "Let's Build Together", 'ar' => 'لنبنِ معًا'],
                ],
            ]),
            // "Building Momentum, One Project At a Time." Each stat card row
            // carries its figure ("150+") as a bilingual `data.value`
            // (ContentItemFields::VALUE), its label ("Projects Delivered") as
            // the row `title`, and its icon as an upload in the row's own
            // `icon_image` collection — not a text slug.
            ContentSectionDefinition::make([
                'section_key' => 'stats',
                'section_items' => true,
                'item_fields' => [ContentItemFields::VALUE, ContentItemFields::ICON_IMAGE],
                'label_en' => 'Stats',
                'label_ar' => 'الإحصائيات',
                'sort_order' => 4,
                'items' => [
                    self::title(1),
                    self::body(2),
                ],
                'default_data' => [
                    'title' => ['en' => 'Building Momentum, One Project At a Time.', 'ar' => 'نبني الزخم، مشروعًا تلو الآخر.'],
                    'body' => [
                        'en' => "We're a growing team of problem solvers and builders, turning ideas into digital solutions that create real impact.",
                        'ar' => 'نحن فريق متنامٍ من حلّالي المشكلات والبنّائين، نحوّل الأفكار إلى حلول رقمية تصنع تأثيرًا حقيقيًا.',
                    ],
                ],
            ]),
            // "Meet the People Behind Pulvent" — only the heading is CMS
            // content. The cards are NOT page_section_items: the public
            // PageSectionResource fills this section's `items` from the
            // published Team Members (TeamMemberResource), so the admin
            // manages the people in Team Members, never here.
            ContentSectionDefinition::make([
                'section_key' => 'team',
                'label_en' => 'Team',
                'label_ar' => 'الفريق',
                'sort_order' => 5,
                'items' => [
                    self::title(1),
                ],
                'default_data' => [
                    'title' => ['en' => 'Meet the People Behind Pulvent', 'ar' => 'تعرّف على فريق بولفنت'],
                ],
            ]),
        ]);
    }

    /**
     * Real Pulvent copy transcribed from design/Services.png. Only the two
     * editorial blocks are CMS content — the hero and the closing "Ready to
     * Build" banner. The category cards and the services listed under the
     * selected category are NOT page_section_items: the cards are the
     * published Service Categories with their published Services nested
     * (ServiceCategoryCardResource, filled into `categories`.items by the
     * public PageSectionResource), and the selected category's services are
     * the page-level, paginated `services` key of the same
     * GET /api/public/pages/services?category_key=… response, straight from
     * the Service module (ServicesPageCatalog). The admin manages both in
     * Service Categories / Services, never here. The category heading under
     * the cards is the selected category's own name — not a CMS field.
     *
     * Same field semantics as Home/About: `title` is the heading, `body` the
     * paragraph, and `subtitle` only a genuine second headline — which on
     * this page only "Ready to Build" / "Something Better?" has. Rows seeded
     * under the earlier placeholder layout ("Our Services" + lorem body)
     * are converged by ServicesPageSeeder::migrateLegacyHeroDefaults(); the
     * earlier `benefits`/`cta` placeholder sections are no longer declared,
     * so they are hidden from Website Content and the public API (their rows
     * stay in the database untouched).
     */
    private static function services(): PageContentDefinition
    {
        return PageContentDefinition::make('services', 'Services', 'الخدمات', [
            self::heroSection(1, [
                'title' => ['en' => 'Solutions That Drive Growth.', 'ar' => 'حلول تدفع النمو.'],
                'body' => [
                    'en' => 'From technology and data to design and digital marketing, we deliver integrated solutions built around your business goals.',
                    'ar' => 'من التقنية والبيانات إلى التصميم والتسويق الرقمي، نقدم حلولاً متكاملة مبنية حول أهداف عملك.',
                ],
            ]),
            // The category cards + the selected category's services. The
            // only editorial content is the label/fallback destination of
            // the "Let's Talk" button every service block carries: the label
            // is the same for every service, so it lives here once rather
            // than on each Service, and a Service's own `cta_link` (Services
            // dashboard) overrides the fallback URL when set. Everything else
            // in this block is business data (see the class docblock).
            ContentSectionDefinition::make([
                'section_key' => 'categories',
                'label_en' => 'Service Categories & Services',
                'label_ar' => 'فئات الخدمات والخدمات',
                'sort_order' => 2,
                'items' => [
                    ContentItemDefinition::make([
                        'key' => 'cta_text',
                        'type' => ContentInputType::ShortText,
                        'label_en' => 'Service Button Text',
                        'label_ar' => 'نص زر الخدمة',
                        'help_en' => 'Label of the button under every service, e.g. "Let\'s Talk". The category cards and the services themselves are managed in Service Categories / Services.',
                        'help_ar' => 'نص الزر أسفل كل خدمة، مثال "لنتحدث". تُدار بطاقات الفئات والخدمات نفسها من فئات الخدمات / الخدمات.',
                        'translatable' => true,
                        'sort_order' => 1,
                    ]),
                    ContentItemDefinition::make([
                        'key' => 'cta_url',
                        'type' => ContentInputType::ShortText,
                        'label_en' => 'Service Button URL (fallback)',
                        'label_ar' => 'رابط زر الخدمة (الافتراضي)',
                        'help_en' => 'e.g. /contact-us — where the button opens for a service that has no CTA link of its own in the Services dashboard.',
                        'help_ar' => 'مثال /contact-us — الصفحة التي يفتحها الزر للخدمة التي ليس لها رابط خاص في لوحة الخدمات.',
                        'sort_order' => 2,
                    ]),
                ],
                'default_data' => [
                    'cta_text' => ['en' => "Let's Talk", 'ar' => 'لنتحدث'],
                    'cta_url' => '/contact-us',
                ],
            ]),
            // Closing banner: two-line heading (title + a genuine second
            // headline in `subtitle`), paragraph, the rocket artwork in the
            // section's own `image` collection, and the button.
            ContentSectionDefinition::make([
                'section_key' => 'ready_to_build',
                'label_en' => 'Ready to Build',
                'label_ar' => 'جاهز للبناء',
                'sort_order' => 3,
                'items' => [
                    self::title(1),
                    self::subtitle(2),
                    self::body(3),
                    self::image(4),
                    self::ctaText(5),
                    self::ctaUrl(6, 'e.g. /contact-us — the page the button opens.', 'مثال /contact-us — الصفحة التي يفتحها الزر.'),
                ],
                'default_data' => [
                    'title' => ['en' => 'Ready to Build', 'ar' => 'جاهز للبناء'],
                    'subtitle' => ['en' => 'Something Better?', 'ar' => 'شيئًا أفضل؟'],
                    'body' => [
                        'en' => "Let's discuss your goals and find the right solution for your business.",
                        'ar' => 'لنناقش أهدافك ونجد الحل المناسب لعملك.',
                    ],
                    'cta_text' => ['en' => "Let's Build Together", 'ar' => 'لنبنِ معًا'],
                    'cta_url' => '/contact-us',
                ],
            ]),
        ]);
    }

    /**
     * Editorial introduction for the Projects listing. Project cards are
     * supplied directly by the Project module at page level, so this page
     * definition intentionally contains no repeatable CMS items.
     */
    private static function projects(): PageContentDefinition
    {
        return PageContentDefinition::make('projects', 'Projects', 'المشاريع', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::title(1),
                    self::body(2),
                ],
                'default_data' => [
                    'title' => ['en' => 'Our Work', 'ar' => 'أعمالنا'],
                    'body' => [
                        'en' => 'From technology and marketing to data and design, we provide the expertise your business needs to grow, adapt, and move forward.',
                        'ar' => 'من التقنية والتسويق إلى البيانات والتصميم، نقدم الخبرة التي يحتاجها عملك للنمو والتكيف والمضي قدمًا.',
                    ],
                ],
            ]),
        ]);
    }

    /**
     * Editorial introduction for the Jobs (Careers) listing at GET /api/jobs.
     * The job cards, search and pagination come straight from the JobPosting
     * module, so — exactly like projects() — this page owns only the hero
     * heading/paragraph plus its page-level SEO (pages.meta_title/
     * meta_description, edited under Page Settings). There is deliberately
     * no Page per posting: a job's own title/content/meta live on its
     * JobPosting row.
     */
    private static function jobs(): PageContentDefinition
    {
        return PageContentDefinition::make('jobs', 'Jobs', 'الوظائف', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::title(1),
                    self::body(2),
                ],
                'default_data' => [
                    'title' => ['en' => 'Join Our Team', 'ar' => 'انضم إلى فريقنا'],
                    'body' => [
                        'en' => "We're always looking for talented people who want to build meaningful digital products. Explore our open roles and find where you fit.",
                        'ar' => 'نبحث دائمًا عن مواهب ترغب في بناء منتجات رقمية ذات أثر. استكشف وظائفنا المتاحة واعثر على مكانك بيننا.',
                    ],
                ],
            ]),
        ]);
    }

    /**
     * Since Phase 3G, privacy-policy is a normal Website Content page with a
     * single `content` section — default_data mirrors the content that
     * previously lived in CmsSeeder's pages.content/meta_* for this slug.
     */
    /**
     * The Figma design's own body copy for this page is literal Lorem Ipsum
     * (no real legal content at all). Per the client, we don't draft legal
     * clauses from scratch — this keeps the starter kit's generic-but-real
     * privacy disclosure template, just branded to Pulvent. It should still
     * be reviewed by the client/counsel before launch.
     */
    private static function privacyPolicy(): PageContentDefinition
    {
        return PageContentDefinition::make('privacy-policy', 'Privacy Policy', 'سياسة الخصوصية', [
            self::staticContentSection([
                'title' => ['en' => 'Privacy Policy', 'ar' => 'سياسة الخصوصية'],
                'body' => [
                    'en' => '<p><em>Last updated: September 2026</em></p><h3>Information We Collect</h3><p>We collect information you provide directly to Pulvent, such as your name, email address, phone number, and any details you share through our contact, booking, or job application forms, as well as usage data collected automatically when you visit our website.</p><h3>How We Use Your Information</h3><p>We use your information to respond to your inquiries, schedule consultations, process job applications, provide and improve our services, and communicate with you about your requests.</p><h3>Data Protection</h3><p>Pulvent implements industry-standard security measures to protect your personal data against unauthorized access, alteration, disclosure, or destruction.</p><h3>Sharing Your Information</h3><p>We do not sell your personal information. We may share it with trusted service providers who help us operate our website and deliver our services, under confidentiality obligations.</p><h3>Your Rights</h3><p>You may request access to, correction of, or deletion of your personal data at any time by contacting us.</p><h3>Contact Us</h3><p>For privacy-related inquiries, please contact us at mh3995945@gmail.com.</p>',
                    'ar' => '<p><em>آخر تحديث: سبتمبر 2026</em></p><h3>المعلومات التي نجمعها</h3><p>نجمع المعلومات التي تقدمها مباشرة لبولفنت، مثل اسمك وبريدك الإلكتروني ورقم هاتفك وأي بيانات تشاركها عبر نماذج التواصل أو حجز المكالمات أو التقديم على الوظائف، بالإضافة إلى بيانات الاستخدام التي يتم جمعها تلقائيًا عند زيارتك لموقعنا.</p><h3>كيف نستخدم معلوماتك</h3><p>نستخدم معلوماتك للرد على استفساراتك، وجدولة الاستشارات، ومعالجة طلبات التوظيف، وتقديم خدماتنا وتحسينها، والتواصل معك بخصوص طلباتك.</p><h3>حماية البيانات</h3><p>تطبق بولفنت تدابير أمنية بمعايير الصناعة لحماية بياناتك الشخصية من الوصول أو التعديل أو الإفصاح أو الإتلاف غير المصرح به.</p><h3>مشاركة معلوماتك</h3><p>نحن لا نبيع بياناتك الشخصية. قد نشاركها مع مزودي خدمات موثوقين يساعدوننا في تشغيل موقعنا وتقديم خدماتنا، وفق التزامات سرية صارمة.</p><h3>حقوقك</h3><p>يمكنك طلب الوصول إلى بياناتك الشخصية أو تصحيحها أو حذفها في أي وقت من خلال التواصل معنا.</p><h3>اتصل بنا</h3><p>للاستفسارات المتعلقة بالخصوصية، يرجى التواصل معنا على mh3995945@gmail.com.</p>',
                ],
                'meta_title' => ['en' => 'Privacy Policy', 'ar' => 'سياسة الخصوصية'],
                'meta_description' => [
                    'en' => 'Learn how Pulvent collects, uses, and protects your personal information.',
                    'ar' => 'تعرّف على كيفية جمع بولفنت لمعلوماتك الشخصية واستخدامها وحمايتها.',
                ],
            ]),
        ]);
    }

    /**
     * Since Phase 3G, terms-and-conditions is a normal Website Content page
     * with a single `content` section — see privacyPolicy() note.
     */
    /** Same note as privacyPolicy() above — generic template, branded, not legal advice. */
    private static function termsAndConditions(): PageContentDefinition
    {
        return PageContentDefinition::make('terms-and-conditions', 'Terms and Conditions', 'الشروط والأحكام', [
            self::staticContentSection([
                'title' => ['en' => 'Terms and Conditions', 'ar' => 'الشروط والأحكام'],
                'body' => [
                    'en' => '<p><em>Last updated: September 2026</em></p><h3>Acceptance of Terms</h3><p>Access to and use of the Pulvent website and services is conditioned on your acceptance of these terms.</p><h3>Use of Service</h3><p>You agree to provide accurate information when submitting a contact request, booking a call, or applying for a job through our website, and to use our website only for lawful purposes.</p><h3>Intellectual Property</h3><p>The Pulvent website and its original content, including text, graphics, and logos, are and will remain the exclusive property of Pulvent.</p><h3>Limitation of Liability</h3><p>Pulvent shall not be liable for any indirect, incidental, or consequential damages arising from your use of the website or services.</p><h3>Changes to Terms</h3><p>We reserve the right to modify these terms at any time. We will provide notice of significant changes on this page.</p>',
                    'ar' => '<p><em>آخر تحديث: سبتمبر 2026</em></p><h3>قبول الشروط</h3><p>يخضع الوصول إلى موقع وخدمات بولفنت واستخدامها لقبولك لهذه الشروط.</p><h3>استخدام الخدمة</h3><p>أنت توافق على تقديم معلومات دقيقة عند إرسال طلب تواصل، أو حجز مكالمة، أو التقديم على وظيفة عبر موقعنا، وعلى استخدام موقعنا للأغراض المشروعة فقط.</p><h3>الملكية الفكرية</h3><p>موقع بولفنت ومحتواه الأصلي، بما في ذلك النصوص والرسومات والشعارات، هي وستبقى ملكية حصرية لبولفنت.</p><h3>تحديد المسؤولية</h3><p>لن تكون بولفنت مسؤولة عن أي أضرار غير مباشرة أو عرضية أو تبعية ناجمة عن استخدامك للموقع أو الخدمات.</p><h3>التغييرات على الشروط</h3><p>نحتفظ بالحق في تعديل هذه الشروط في أي وقت. سنقدم إشعارًا بالتغييرات الجوهرية على هذه الصفحة.</p>',
                ],
                'meta_title' => ['en' => 'Terms and Conditions', 'ar' => 'الشروط والأحكام'],
                'meta_description' => [
                    'en' => 'Read the terms and conditions for using the Pulvent website and services.',
                    'ar' => 'اطّلع على الشروط والأحكام الخاصة باستخدام موقع وخدمات بولفنت.',
                ],
            ]),
        ]);
    }

    /** Contact Us editorial copy and the page-owned office map pin. */
    private static function contactUs(): PageContentDefinition
    {
        return PageContentDefinition::make('contact-us', 'Contact Us', 'اتصل بنا', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::title(1),
                    self::subtitle(2),
                    self::body(3),
                ],
                'default_data' => [
                    'title' => ['en' => "Let's Build Something", 'ar' => 'لنبنِ شيئًا'],
                    'subtitle' => ['en' => 'Amazing Together', 'ar' => 'رائعًا معًا'],
                    'body' => [
                        'en' => "Have an idea, a challenge, or a project in mind? Tell us what you're looking for, and let's turn it into a smart digital solution.",
                        'ar' => 'عندك فكرة أو تحدٍ أو مشروع في بالك؟ قولنا محتاج إيه، وهنحولها لحل رقمي ذكي.',
                    ],
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'get_in_touch',
                'label_en' => 'Get In Touch',
                'label_ar' => 'تواصل معنا',
                'sort_order' => 2,
                'items' => [
                    self::title(1),
                    ContentItemDefinition::make([
                        'key' => 'latitude',
                        'type' => ContentInputType::Decimal,
                        'label_en' => 'Map Latitude',
                        'label_ar' => 'خط العرض للخريطة',
                        'help_en' => 'Decimal degrees used to place the office pin on the Contact Us map.',
                        'help_ar' => 'بالدرجات العشرية لتحديد موقع المكتب على خريطة صفحة اتصل بنا.',
                        'sort_order' => 2,
                        'settings' => ['step' => 'any'],
                    ]),
                    ContentItemDefinition::make([
                        'key' => 'longitude',
                        'type' => ContentInputType::Decimal,
                        'label_en' => 'Map Longitude',
                        'label_ar' => 'خط الطول للخريطة',
                        'help_en' => 'Decimal degrees used to place the office pin on the Contact Us map.',
                        'help_ar' => 'بالدرجات العشرية لتحديد موقع المكتب على خريطة صفحة اتصل بنا.',
                        'sort_order' => 3,
                        'settings' => ['step' => 'any'],
                    ]),
                ],
                'default_data' => [
                    'title' => ['en' => 'Get In Touch', 'ar' => 'تواصل معنا'],
                    'latitude' => 30.0920,
                    'longitude' => 31.3372,
                ],
            ]),
        ]);
    }

    /**
     * Booking Call editorial copy transcribed from design/Booking Call.png.
     * Three CMS sections: the hero (title = "Let's Talk About", a genuine
     * secondary heading `subtitle` = "Your Project", `body` = the paragraph
     * under them), the "Meet with Our Sales Team" card and the "Why Talk
     * With Pulvent?" cards.
     *
     * `sales_meeting` keeps its meeting-duration badge structured in `data`:
     * a bilingual `duration_label` ("Meeting Duration") and an integer
     * `duration_minutes` (30), so the frontend can pluralise/localise
     * "30 Minutes" / "30 دقيقة" itself instead of receiving one opaque
     * string. This is editorial copy only — the calendar and time slots the
     * design shows next to it are served by the existing Booking module
     * (BookingController: /booking/availability, driven by the `booking_*`
     * Settings), which this page does not duplicate.
     *
     * `why_talk_with_us` cards are page_section_items (title, description
     * and an uploaded `icon_image`), seeded by BookingCallSeeder; the admin
     * can add, reorder or remove cards freely — four is only the seed.
     */
    private static function bookingCall(): PageContentDefinition
    {
        return PageContentDefinition::make('booking-call', 'Booking Call', 'حجز مكالمة', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::title(1),
                    self::subtitle(2),
                    self::body(3),
                ],
                'default_data' => [
                    'title' => ['en' => "Let's Talk About", 'ar' => 'لنتحدث عن'],
                    'subtitle' => ['en' => 'Your Project', 'ar' => 'مشروعك'],
                    'body' => [
                        'en' => "Have an idea, a challenge, or a project in mind? Tell us what you're looking for, and let's turn it into a smart digital solution.",
                        'ar' => 'عندك فكرة أو تحدٍ أو مشروع في بالك؟ قولنا محتاج إيه، وهنحولها لحل رقمي ذكي.',
                    ],
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'sales_meeting',
                'label_en' => 'Meet with Our Sales Team',
                'label_ar' => 'اجتمع مع فريق المبيعات',
                'sort_order' => 2,
                'items' => [
                    self::title(1),
                    self::body(2),
                    ContentItemDefinition::make([
                        'key' => 'duration_label',
                        'type' => ContentInputType::ShortText,
                        'label_en' => 'Duration Label (English)',
                        'label_ar' => 'تسمية المدة (عربي)',
                        'help_en' => 'The caption next to the meeting length, e.g. "Meeting Duration".',
                        'help_ar' => 'النص المعروض بجوار مدة الاجتماع، مثال "مدة الاجتماع".',
                        'translatable' => true,
                        'sort_order' => 3,
                    ]),
                    ContentItemDefinition::make([
                        'key' => 'duration_minutes',
                        'type' => ContentInputType::Integer,
                        'label_en' => 'Duration Minutes',
                        'label_ar' => 'مدة الاجتماع بالدقائق',
                        'help_en' => 'Whole minutes only; the website renders it as "30 Minutes" / "30 دقيقة".',
                        'help_ar' => 'بالدقائق الصحيحة فقط؛ يعرضها الموقع على شكل "30 Minutes" / "30 دقيقة".',
                        'sort_order' => 4,
                        'settings' => ['min' => 1, 'default' => 30],
                    ]),
                ],
                'default_data' => [
                    'title' => ['en' => 'Meet with Our Sales Team', 'ar' => 'اجتمع مع فريق المبيعات لدينا'],
                    'body' => [
                        'en' => 'Your meeting will be with one of our experienced Sales Representatives, who will understand your needs and help you move forward.',
                        'ar' => 'سيكون اجتماعك مع أحد ممثلي المبيعات ذوي الخبرة لدينا، الذي سيفهم احتياجاتك ويساعدك على المضي قدمًا.',
                    ],
                    'duration_label' => ['en' => 'Meeting Duration', 'ar' => 'مدة الاجتماع'],
                    'duration_minutes' => 30,
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'why_talk_with_us',
                'section_items' => true,
                'item_fields' => [ContentItemFields::ICON_IMAGE],
                'label_en' => 'Why Talk With Pulvent',
                'label_ar' => 'لماذا تتحدث مع بولفنت',
                'sort_order' => 3,
                'items' => [
                    self::title(1),
                    self::body(2),
                ],
                'default_data' => [
                    'title' => ['en' => 'Why Talk With Pulvent?', 'ar' => 'لماذا تتحدث مع بولفنت؟'],
                    'body' => [
                        'en' => "We're committed to building a trusted partnership with you, based on transparency and value.",
                        'ar' => 'نلتزم ببناء شراكة موثوقة معك، قائمة على الشفافية والقيمة.',
                    ],
                ],
            ]),
        ]);
    }

    /**
     * Single-section shape shared by the static pages: title, rich body,
     * and meta title/description — all translatable, all stored in `data`.
     * A page may append its own extra items after the shared four.
     *
     * @param  array<string, mixed>  $defaultData
     * @param  list<ContentItemDefinition>  $extraItems
     */
    private static function staticContentSection(array $defaultData, array $extraItems = []): ContentSectionDefinition
    {
        return ContentSectionDefinition::make([
            'section_key' => 'content',
            'label_en' => 'Content',
            'label_ar' => 'المحتوى',
            'sort_order' => 1,
            'items' => [
                self::title(1),
                ContentItemDefinition::make([
                    'key' => 'body',
                    'type' => ContentInputType::RichText,
                    'label_en' => 'Body',
                    'label_ar' => 'النص',
                    'translatable' => true,
                    'sort_order' => 2,
                ]),
                ContentItemDefinition::make([
                    'key' => 'meta_title',
                    'type' => ContentInputType::ShortText,
                    'label_en' => 'Meta Title',
                    'label_ar' => 'عنوان الميتا',
                    'translatable' => true,
                    'sort_order' => 3,
                ]),
                ContentItemDefinition::make([
                    'key' => 'meta_description',
                    'type' => ContentInputType::LongText,
                    'label_en' => 'Meta Description',
                    'label_ar' => 'وصف الميتا',
                    'translatable' => true,
                    'sort_order' => 4,
                ]),
                ...$extraItems,
            ],
            'default_data' => $defaultData,
        ]);
    }

    /** @param  array<string, mixed>  $defaultData  Merged on top of the structural default attribute payload. */
    /**
     * A section whose real content is a repeatable, image-carrying list
     * managed entirely through `page_section_items` (see PageSectionItem) —
     * this definition only gives the admin a `title` field to label the
     * section itself. `section_items` makes PageSectionResource render the
     * child rows as an inline repeater under those fields.
     *
     * @param  list<string>  $itemFields  ContentItemFields the rows carry on top of the generic columns.
     */
    private static function itemsOnlySection(string $sectionKey, string $labelEn, string $labelAr, int $sortOrder, string $internalTitle, array $itemFields = []): ContentSectionDefinition
    {
        return ContentSectionDefinition::make([
            'section_key' => $sectionKey,
            'label_en' => $labelEn,
            'label_ar' => $labelAr,
            'sort_order' => $sortOrder,
            'section_items' => true,
            'item_fields' => $itemFields,
            'items' => [
                self::title(1),
            ],
            'default_data' => [
                'title' => ['en' => $internalTitle, 'ar' => $internalTitle],
            ],
        ]);
    }

    private static function title(int $sortOrder): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'title',
            'type' => ContentInputType::ShortText,
            'label_en' => 'Title (English)',
            'label_ar' => 'العنوان (عربي)',
            'translatable' => true,
            'sort_order' => $sortOrder,
        ]);
    }

    private static function subtitle(int $sortOrder): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'subtitle',
            'type' => ContentInputType::ShortText,
            'label_en' => 'Subtitle (English)',
            'label_ar' => 'العنوان الفرعي (عربي)',
            'translatable' => true,
            'sort_order' => $sortOrder,
        ]);
    }

    private static function body(int $sortOrder): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'body',
            'type' => ContentInputType::LongText,
            'label_en' => 'Body (English)',
            'label_ar' => 'النص (عربي)',
            'translatable' => true,
            'sort_order' => $sortOrder,
        ]);
    }

    private static function itemsRepeater(int $sortOrder, string $labelEn = 'Items', string $labelAr = 'العناصر'): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'items',
            'type' => ContentInputType::Repeater,
            'label_en' => $labelEn,
            'label_ar' => $labelAr,
            'sort_order' => $sortOrder,
            'schema' => [
                ContentItemDefinition::make([
                    'key' => 'label',
                    'type' => ContentInputType::ShortText,
                    'label_en' => 'Label (English)',
                    'label_ar' => 'التسمية (عربي)',
                    'translatable' => true,
                ]),
            ],
        ]);
    }

    /**
     * Maps directly onto the PageSection model's `background` media
     * collection (see PageSection::registerMediaCollections()) — the item
     * key intentionally matches the collection name so ContentInputFactory
     * can bind a SpatieMediaLibraryFileUpload to it without extra config.
     */
    private static function backgroundImage(int $sortOrder): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'background',
            'type' => ContentInputType::Image,
            'label_en' => 'Background Image',
            'label_ar' => 'صورة الخلفية',
            'sort_order' => $sortOrder,
        ]);
    }

    /**
     * Maps onto PageSection's `image` media collection, the same way
     * backgroundImage() maps onto `background`.
     */
    private static function image(int $sortOrder): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'image',
            'type' => ContentInputType::Image,
            'label_en' => 'Image',
            'label_ar' => 'الصورة',
            'sort_order' => $sortOrder,
        ]);
    }

    /**
     * Flat button label/URL pair (`cta_text` translatable + `cta_url`) used by
     * the Home sections, as opposed to the composite Cta input. Kept flat so
     * the URL can be a frontend route like "/projects" — the Cta composite's
     * URL input only accepts absolute URLs. The public PageSectionResource
     * surfaces the pair as button_text/button_url as well.
     */
    private static function ctaText(int $sortOrder): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'cta_text',
            'type' => ContentInputType::ShortText,
            'label_en' => 'Button Text',
            'label_ar' => 'نص الزر',
            'translatable' => true,
            'sort_order' => $sortOrder,
        ]);
    }

    private static function ctaUrl(int $sortOrder, string $helpEn, string $helpAr): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'cta_url',
            'type' => ContentInputType::ShortText,
            'label_en' => 'Button URL',
            'label_ar' => 'رابط الزر',
            'help_en' => $helpEn,
            'help_ar' => $helpAr,
            'sort_order' => $sortOrder,
        ]);
    }

    private static function cta(int $sortOrder): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'cta',
            'type' => ContentInputType::Cta,
            'label_en' => 'Call to Action',
            'label_ar' => 'دعوة لاتخاذ إجراء',
            'sort_order' => $sortOrder,
        ]);
    }

    /**
     * @param  array<string, mixed>  $defaultData  Merged on top of title/body defaults for the hero section.
     * @param  bool  $withSubtitle  Adds a `subtitle` input for a hero whose design
     *                              has a genuine second headline under the title
     *                              (About Us: "Technology. Creativity. Real Impact.").
     */
    private static function heroSection(int $sortOrder, array $defaultData, bool $withSubtitle = false): ContentSectionDefinition
    {
        return ContentSectionDefinition::make([
            'section_key' => 'hero',
            'label_en' => 'Hero',
            'label_ar' => 'القسم الرئيسي',
            'sort_order' => $sortOrder,
            'items' => [
                self::title(1),
                ...($withSubtitle ? [self::subtitle(2)] : []),
                self::body(3),
                self::backgroundImage(4),
            ],
            'default_data' => $defaultData,
        ]);
    }
}
