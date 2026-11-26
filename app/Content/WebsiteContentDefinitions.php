<?php

namespace App\Content;

use App\Support\Content\Definitions\ContentItemDefinition;
use App\Support\Content\Definitions\ContentItemFields;
use App\Support\Content\Definitions\ContentSectionDefinition;
use App\Support\Content\Definitions\PageContentDefinition;
use App\Support\Content\Enums\ContentInputType;

/**
 * TheVTravel's Website Content structure: which pages the admin can edit,
 * which sections each page has, and which field each section's design needs.
 *
 * This class is the only place that knows the concrete page/section/item
 * shape — it must never be imported by the generic Support\Content core, and
 * it must never reference product-specific business models. Every page here
 * is transcribed from the implemented frontend in vtravel-design: a section
 * exists because the design renders it, and carries exactly the fields that
 * design has. The words themselves live in database/data/pages (see
 * PageContentData), so a section's default copy and the child rows a seeder
 * creates are read from one file.
 *
 * `default_data` on each section is the entire JSON payload written into
 * page_sections.data for a newly created row — including title/subtitle/
 * body, which moved out of their legacy root columns in Phase 3F. The
 * legacy title/subtitle/body columns still exist on the table (for
 * rollback/transition) but are no longer written by the seeder for new
 * rows; PageSectionResource and the public API both read/write
 * title/subtitle/body exclusively through `data` now.
 *
 * Every page is on the six-language tab layout (PageContentDefinition::
 * $localeTabs): one tab per public content language, with the shared,
 * store-once settings — media, icons, ordering, link targets — outside the
 * tabs. The starter kit's side-by-side English/Arabic field pairs are gone
 * along with the starter's own pages; what Arabic content the database still
 * holds is still served (see PublicLocales), it is simply not what new
 * content is written in.
 */
class WebsiteContentDefinitions
{
    /** @return list<PageContentDefinition> */
    public static function all(): array
    {
        return [
            self::home(),
            self::journeys(),
            self::aboutUs(),
            self::howBookingWorks(),
            self::faq(),
            self::contactUs(),
            self::transfers(),
            self::privacyPolicy(),
            self::termsAndConditions(),
            self::shared(),
        ];
    }

    private static function transfers(): PageContentDefinition
    {
        return PageContentDefinition::make('transfers', 'Private Transfers', 'الانتقالات الخاصة', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'الغلاف',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 2),
                    self::plainItem('cta_text', ContentInputType::ShortText, 'Booking Button', 'زر الحجز', 3),
                ],
                'default_data' => PageContentData::section('transfers', 'hero'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'prices',
                'label_en' => 'Transfer Prices',
                'label_ar' => 'أسعار الانتقالات',
                'sort_order' => 2,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                    self::plainItem('image_alt', ContentInputType::ShortText, 'Image Description', 'وصف الصورة', 2),
                    ContentItemDefinition::make([
                        'key' => 'image',
                        'type' => ContentInputType::Image,
                        'label_en' => 'Price-list Image',
                        'label_ar' => 'صورة قائمة الأسعار',
                        'help_en' => 'One shared image for all languages. Upload the full-resolution price list. Remove it to hide the prices section. Changes appear after saving.',
                        'help_ar' => 'صورة مشتركة لكل اللغات. ارفع قائمة الأسعار بالدقة الكاملة. احذف الصورة لإخفاء قسم الأسعار. تظهر التغييرات بعد الحفظ.',
                        'sort_order' => 3,
                    ]),
                ],
                'default_data' => PageContentData::section('transfers', 'prices'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'cta',
                'label_en' => 'Booking CTA',
                'label_ar' => 'دعوة الحجز',
                'sort_order' => 3,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 2),
                    self::plainItem('cta_text', ContentInputType::ShortText, 'Booking Button', 'زر الحجز', 3),
                ],
                'default_data' => PageContentData::section('transfers', 'cta'),
            ]),
        ], localeTabs: true);
    }

    /**
     * The home page (vtravel-design/pages/index.vue).
     *
     * The journey cards and the destination cards are Journey and
     * Destination records, not content written here — these sections carry
     * only the words around them. The page's own SEO lives on its `pages`
     * row (Website Content → Home Page → Page Settings), not in a section.
     */
    private static function home(): PageContentDefinition
    {
        return PageContentDefinition::make('home', 'Home', 'الرئيسية', [
            ContentSectionDefinition::make([
                'section_key' => 'journeys_hero',
                'label_en' => 'Journeys Hero',
                'label_ar' => 'الواجهة الرئيسية للرحلات',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1, 'The small line above the page title.', 'السطر الصغير فوق عنوان الصفحة.'),
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::ShortText, 'Tagline', 'الشعار', 3),
                    self::plainItem('sub_body', ContentInputType::LongText, 'Description', 'الوصف', 4),
                    self::plainItem('image_alt', ContentInputType::ShortText, 'Hero Image Description', 'وصف صورة الغلاف', 5, 'Read out by screen readers in place of the hero photo.', 'يقرأه قارئ الشاشة بدلاً من صورة الغلاف.'),
                    ContentItemDefinition::make([
                        'key' => 'image',
                        'type' => ContentInputType::Image,
                        'label_en' => 'Hero Image',
                        'label_ar' => 'صورة الغلاف',
                        'help_en' => 'Optional. Leave this empty to keep the built-in hero photo, which has its own light and dark version; an image uploaded here replaces both.',
                        'help_ar' => 'اختياري. اتركه فارغًا للإبقاء على صورة الغلاف الأصلية، التي لها نسخة للوضع الفاتح وأخرى للداكن؛ الصورة التي ترفعها هنا تحل محل النسختين.',
                        'sort_order' => 6,
                    ]),
                ],
                'default_data' => [
                    'subtitle' => [
                        'en' => 'Private journeys across Egypt',
                        'fr' => 'Voyages privés à travers l’Égypte',
                        'de' => 'Privatreisen durch Ägypten',
                        'ru' => 'Частные путешествия по Египту',
                        'zh' => '穿越埃及的私人旅程',
                        'uk' => 'Приватні подорожі Єгиптом',
                    ],
                    'title' => [
                        'en' => 'Journeys across Egypt',
                        'fr' => 'Voyages à travers l’Égypte',
                        'de' => 'Reisen durch Ägypten',
                        'ru' => 'Путешествия по Египту',
                        'zh' => '埃及深度旅程',
                        'uk' => 'Подорожі Єгиптом',
                    ],
                    'body' => [
                        'en' => 'Timeless places. Personal pace.',
                        'fr' => 'Des lieux intemporels. Rythme personnel.',
                        'de' => 'Zeitlose Orte. Persönliches Tempo.',
                        'ru' => 'Вечные места. Персональный темп.',
                        'zh' => '永恒之地，随心而行。',
                        'uk' => 'Позачасові місця. Власний ритм.',
                    ],
                    'sub_body' => [
                        'en' => 'Handpicked private journeys, locally planned and paid at the start of your trip.',
                        'fr' => 'Voyages privés triés sur le volet, planifiés localement et payés au début de votre voyage.',
                        'de' => 'Handverlesene Privatreisen, vor Ort geplant und zu Beginn Ihrer Reise bezahlt.',
                        'ru' => 'Отобранные частные поездки, запланированные на месте и оплачиваемые в начале поездки.',
                        'zh' => '精心甄选的私人旅程，由本地团队规划，行程开始时付款。',
                        'uk' => 'Ретельно відібрані приватні подорожі, сплановані на місці та сплачені на початку поїздки.',
                    ],
                    'image_alt' => [
                        'en' => 'A felucca sailing on the Nile below desert cliffs at sunset',
                        'fr' => 'Une felouque naviguant sur le Nil au-dessous des falaises du désert au coucher du soleil',
                        'de' => 'Eine Feluke segelt bei Sonnenuntergang auf dem Nil unterhalb der Wüstenklippen',
                        'ru' => 'Фелюга, плывущая по Нилу под пустынными скалами на закате.',
                        'zh' => '夕阳下，一艘费卢卡帆船在沙漠峭壁下的尼罗河上航行',
                        'uk' => 'Фелюка пливе Нілом під пустельними скелями на заході сонця',
                    ],
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'featured_journeys',
                'label_en' => 'Featured Journeys',
                'label_ar' => 'الرحلات المميزة',
                'sort_order' => 2,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 2, 'Which journeys appear here is set on each journey, under "Feature on the home page".', 'يتم تحديد الرحلات التي تظهر هنا من صفحة كل رحلة، عبر خيار «إبراز في الصفحة الرئيسية».'),
                ],
                'default_data' => [
                    'title' => [
                        'en' => 'Featured journeys',
                        'fr' => 'Voyages en vedette',
                        'de' => 'Ausgewählte Reisen',
                        'ru' => 'Рекомендуемые путешествия',
                        'zh' => '精选旅程',
                        'uk' => 'Обрані подорожі',
                    ],
                    'body' => [
                        'en' => 'Start with a few of our private experiences across Egypt.',
                        'fr' => 'Commencez par quelques-unes de nos expériences privées à travers l’Égypte.',
                        'de' => 'Beginnen Sie mit einigen unserer privaten Erlebnisse in ganz Ägypten.',
                        'ru' => 'Начните с нескольких наших личных впечатлений в Египте.',
                        'zh' => '不妨先从我们在埃及的几段私人体验开始。',
                        'uk' => 'Почніть із кількох наших приватних вражень по всьому Єгипту.',
                    ],
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'why_travel',
                'label_en' => 'Why Travel With Us',
                'label_ar' => 'لماذا تسافر معنا',
                'sort_order' => 3,
                'section_items' => true,
                'item_icon_options' => ContentIcons::options(),
                'item_fields' => [ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'item_image' => false,
                'item_link' => false,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                ],
                'default_data' => [
                    'title' => [
                        'en' => 'Why travel with us',
                        'fr' => 'Pourquoi voyager avec nous',
                        'de' => 'Warum mit uns reisen?',
                        'ru' => 'Почему стоит путешествовать с нами',
                        'zh' => '为什么选择我们',
                        'uk' => 'Чому варто подорожувати з нами',
                    ],
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'popular_destinations',
                'label_en' => 'Popular Destinations',
                'label_ar' => 'الوجهات الشائعة',
                'sort_order' => 4,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 2, 'The cards themselves are Destinations — their names and photos are edited there.', 'البطاقات نفسها هي «الوجهات» — تُحرَّر أسماؤها وصورها من هناك.'),
                ],
                'default_data' => [
                    'title' => [
                        'en' => 'Popular destinations',
                        'fr' => 'Destinations populaires',
                        'de' => 'Beliebte Reiseziele',
                        'ru' => 'Популярные направления',
                        'zh' => '热门目的地',
                        'uk' => 'Популярні напрямки',
                    ],
                    'body' => [
                        'en' => 'Ancient wonders, river landscapes and a pace that feels like yours.',
                        'fr' => 'Des merveilles anciennes, des paysages fluviaux et un rythme qui vous ressemble.',
                        'de' => 'Antike Wunder, Flusslandschaften und ein Tempo, das sich wie Ihres anfühlt.',
                        'ru' => 'Древние чудеса, речные пейзажи и темп, похожий на ваш.',
                        'zh' => '古老奇观、河畔风光，以及属于您的节奏。',
                        'uk' => 'Давні дива, річкові краєвиди та ритм, що відчувається своїм.',
                    ],
                ],
            ]),
            // The transfer banner at the foot of the page
            // (vtravel-design/components/TransferBanner.vue). Its words,
            // photo and button label are content; what the button does —
            // opening the transfer request flow — is the frontend's, and is
            // not configured here.
            ContentSectionDefinition::make([
                'section_key' => 'transfer_banner',
                'label_en' => 'Transfer Banner',
                'label_ar' => 'بانر خدمة النقل',
                'sort_order' => 5,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1, 'The small line above the heading.', 'السطر الصغير فوق العنوان.'),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 3),
                    self::plainItem('cta_text', ContentInputType::ShortText, 'Button Text', 'نص الزر', 4, 'The button opens the transfer request panel; it has no address to set.', 'يفتح الزر لوحة طلب النقل، ولا يحتاج إلى رابط.'),
                    self::imageAlt(5),
                    self::sectionImage(6, 'Banner Photo', 'صورة البانر', 'Shown beside the text. Replacing it here replaces it on the site.', 'تظهر بجانب النص. استبدالها هنا يستبدلها على الموقع.'),
                ],
                'default_data' => PageContentData::page('home')['transfer_banner'],
            ]),
        ], localeTabs: true);
    }

    /**
     * The /journeys catalogue page (vtravel-design/pages/journeys/index.vue).
     *
     * Only the hero is editorial: the heading, the two lines under it, the
     * photo and its description. Everything else on that page is either a
     * Journey record (the cards) or interface text the frontend translates
     * itself (the breadcrumb, the filter labels, the sort options, the
     * "no journeys match these filters" state) — none of which belongs in
     * the CMS, where an admin would be editing the furniture rather than
     * the content.
     */
    private static function journeys(): PageContentDefinition
    {
        return PageContentDefinition::make('journeys', 'Journeys', 'الرحلات', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Intro Paragraph', 'الفقرة التعريفية', 2, 'Each line break is kept as a line break on wide screens.', 'يتم الحفاظ على فواصل الأسطر كما هي على الشاشات الكبيرة.'),
                    self::plainItem('image_alt', ContentInputType::ShortText, 'Hero Image Description', 'وصف صورة الغلاف', 3, 'Read out by screen readers in place of the hero photo.', 'يقرأه قارئ الشاشة بدلاً من صورة الغلاف.'),
                    ContentItemDefinition::make([
                        'key' => 'image',
                        'type' => ContentInputType::Image,
                        'label_en' => 'Hero Image',
                        'label_ar' => 'صورة الغلاف',
                        'help_en' => 'Optional. Leave this empty to keep the built-in hero photo, which has its own light and dark version; an image uploaded here replaces both.',
                        'help_ar' => 'اختياري. اتركه فارغًا للإبقاء على صورة الغلاف الأصلية، التي لها نسخة للوضع الفاتح وأخرى للداكن؛ الصورة التي ترفعها هنا تحل محل النسختين.',
                        'sort_order' => 4,
                    ]),
                ],
                'default_data' => [
                    'title' => [
                        'en' => 'All Journeys',
                        'fr' => 'Tous les voyages',
                        'de' => 'Alle Reisen',
                        'ru' => 'Все путешествия',
                        'zh' => '全部旅程',
                        'uk' => 'Усі подорожі',
                    ],
                    'body' => [
                        'en' => "Handpicked private experiences across Egypt.\nYou choose the date. We take care of the rest.",
                        'fr' => "Expériences privées triées sur le volet à travers l’Égypte.\nVous choisissez la date. Nous nous occupons du reste.",
                        'de' => "Handverlesene private Erlebnisse in ganz Ägypten.\nSie wählen das Datum. Wir kümmern uns um den Rest.",
                        'ru' => "Отобранный частный опыт по всему Египту.\nВы выбираете дату. Мы позаботимся обо всем остальном.",
                        'zh' => "精心甄选的埃及私人体验。\n您选择日期，其余的交给我们。",
                        'uk' => "Ретельно відібрані приватні враження по всьому Єгипту.\nВи обираєте дату. Про решту піклуємося ми.",
                    ],
                    'image_alt' => [
                        'en' => 'A felucca sailing past an ancient Nile temple at sunset',
                        'fr' => 'Une felouque naviguant devant un ancien temple du Nil au coucher du soleil',
                        'de' => 'Eine Feluke segelt bei Sonnenuntergang an einem alten Niltempel vorbei',
                        'ru' => 'Фелюга, проплывающая мимо древнего храма Нила на закате',
                        'zh' => '夕阳下，一艘费卢卡帆船驶过尼罗河畔的古老神庙',
                        'uk' => 'Фелюка пливе на заході сонця повз давній храм на Нілі',
                    ],
                ],
            ]),
        ], localeTabs: true);
    }

    /**
     * The About page (vtravel-design/pages/about.vue).
     *
     * Eight blocks, in the order the page renders them. The four lists —
     * the philosophy cards, the four-step process, the three booking steps
     * and the values — are `page_section_items` rows rather than fields, so
     * each one keeps its own icon and position and an admin can add or
     * remove one. The booking steps' numbers ("1", "2", "3") are not
     * stored: the frontend derives them from row order, so reordering can
     * never leave the numbering wrong.
     *
     * The destination list is copy, not links: the design gives each place a
     * name and two lines about it and points nowhere, so these are the
     * page's own rows. The footer's Journeys column, which does link, reads
     * Destination records instead — see shared().
     */
    private static function aboutUs(): PageContentDefinition
    {
        return PageContentDefinition::make('about-us', 'About Us', 'من نحن', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1, 'The small line above the page title.', 'السطر الصغير فوق عنوان الصفحة.'),
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'Intro Paragraph', 'الفقرة التعريفية', 3),
                    self::imageAlt(4),
                    self::heroImage(5),
                ],
                'default_data' => PageContentData::section('about', 'hero'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'philosophy',
                'label_en' => 'Our Philosophy',
                'label_ar' => 'فلسفتنا',
                'sort_order' => 2,
                'section_items' => true,
                'item_icon_options' => ContentIcons::options(),
                'item_fields' => [ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'item_image' => false,
                'item_link' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 3),
                ],
                'default_data' => PageContentData::section('about', 'philosophy'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'route_horizon',
                'label_en' => 'Route & Horizon',
                'label_ar' => 'المسار والأفق',
                'sort_order' => 3,
                'section_items' => true,
                'item_icon_options' => ContentIcons::options(),
                'item_fields' => [ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'item_image' => false,
                'item_link' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::LongText, 'Heading', 'العنوان', 2, 'Each line break is kept as a line break.', 'يتم الحفاظ على فواصل الأسطر كما هي.'),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 3),
                ],
                'default_data' => PageContentData::section('about', 'route_horizon'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'booking_steps',
                'label_en' => 'How TheVTravel Works',
                'label_ar' => 'كيف نعمل',
                'sort_order' => 4,
                'section_items' => true,
                // The steps are numbered by position and have no icons.
                'item_icon_options' => [],
                'item_image' => false,
                'item_link' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                    self::plainItem('payment_note', ContentInputType::ShortText, 'Payment Note', 'ملاحظة الدفع', 3, 'The reassurance line under the steps.', 'سطر الطمأنة أسفل الخطوات.'),
                ],
                'default_data' => PageContentData::section('about', 'booking_steps'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'people',
                'label_en' => 'People-Focused Service',
                'label_ar' => 'خدمة تركز على الإنسان',
                'sort_order' => 5,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 3),
                    self::imageAlt(4),
                    self::sectionImage(5, 'Photo', 'الصورة', 'The photo beside the text.', 'الصورة المجاورة للنص.'),
                ],
                'default_data' => PageContentData::section('about', 'people'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'destinations',
                'label_en' => 'Destinations',
                'label_ar' => 'الوجهات',
                'sort_order' => 6,
                'section_items' => true,
                'item_icon_options' => ContentIcons::options(),
                'item_fields' => [ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'item_image' => false,
                'item_link' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                ],
                'default_data' => PageContentData::section('about', 'destinations'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'values',
                'label_en' => 'Responsible Guest Care',
                'label_ar' => 'رعاية مسؤولة للضيوف',
                'sort_order' => 7,
                'section_items' => true,
                'item_icon_options' => ContentIcons::options(),
                'item_fields' => [ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'item_image' => false,
                'item_link' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 3),
                ],
                'default_data' => PageContentData::section('about', 'values'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'cta',
                'label_en' => 'Closing Call To Action',
                'label_ar' => 'الدعوة الختامية',
                'sort_order' => 8,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 2),
                    self::plainItem('cta_text', ContentInputType::ShortText, 'Button Text', 'نص الزر', 3),
                    self::linkTarget('cta_url', 4, 'Button Link', 'رابط الزر'),
                    self::imageAlt(5),
                ],
                'default_data' => PageContentData::section('about', 'cta'),
            ]),
        ], localeTabs: true);
    }

    /**
     * The FAQ page (vtravel-design/pages/faq.vue).
     *
     * Only the page's own words are here. The questions, their answers and
     * the category chips they are filtered by are Faq and FaqCategory
     * records — the modules the dashboard already has — so there is no
     * second copy of a question to keep in step. The "All Questions" chip is
     * not a category either: it is the unfiltered state, and the frontend
     * owns its label.
     */
    private static function faq(): PageContentDefinition
    {
        return PageContentDefinition::make('faq', 'FAQ', 'الأسئلة الشائعة', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Intro Paragraph', 'الفقرة التعريفية', 2, 'Each line break is kept as a line break on wide screens.', 'يتم الحفاظ على فواصل الأسطر كما هي على الشاشات الكبيرة.'),
                    self::imageAlt(3),
                    self::heroImage(4),
                ],
                'default_data' => PageContentData::section('faq', 'hero'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'help',
                'label_en' => 'Still Have Questions',
                'label_ar' => 'لا تزال لديك أسئلة',
                'sort_order' => 2,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 2),
                    self::plainItem('cta_text', ContentInputType::ShortText, 'WhatsApp Button Text', 'نص زر واتساب', 3, 'The button opens the WhatsApp link from Settings → Social; it is disabled while that is empty.', 'يفتح الزر رابط واتساب من الإعدادات ← التواصل الاجتماعي، ويبقى معطلاً ما لم يتم تعيينه.'),
                ],
                'default_data' => PageContentData::section('faq', 'help'),
            ]),
        ], localeTabs: true);
    }

    /**
     * The Contact page (vtravel-design/pages/contact.vue).
     *
     * The three contact channels and the three "what can we help you with"
     * cards are `page_section_items` rows: each carries its icon, its words
     * and its own target. A row's `subtitle` is the label of its link — the
     * address itself on the email cards, "Open WhatsApp" on the first — and
     * the WhatsApp row's target is deliberately left empty so the WhatsApp
     * link in Settings → Social stays the one place that holds it.
     *
     * The message form is not modelled here. Its field labels are interface
     * text the frontend translates itself, and submitting it is outside this
     * content model — only the words around it are editable.
     *
     * The five questions in the page's own FAQ block are this page's rows,
     * not FAQ records: they are the contact page's copy, different questions
     * from the catalogue the FAQ page publishes, and pushing them into the
     * FAQ module would put a "Contact" chip on that page's filter.
     */
    private static function contactUs(): PageContentDefinition
    {
        return PageContentDefinition::make('contact-us', 'Contact Us', 'اتصل بنا', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'Intro Paragraph', 'الفقرة التعريفية', 3, 'Each line break is kept as a line break.', 'يتم الحفاظ على فواصل الأسطر كما هي.'),
                    self::plainItem('reply_note', ContentInputType::ShortText, 'Reply Note', 'ملاحظة الرد', 4, 'The reassurance line beside the person icon.', 'سطر الطمأنة بجانب أيقونة الشخص.'),
                    self::imageAlt(5),
                    self::heroImage(6),
                ],
                'default_data' => PageContentData::section('contact', 'hero'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'methods',
                'label_en' => 'Contact Channels',
                'label_ar' => 'قنوات التواصل',
                'sort_order' => 2,
                'section_items' => true,
                'item_fields' => [ContentItemFields::SUBTITLE, ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'item_icon_options' => ContentIcons::options(),
                'item_image' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Reassurance Note', 'ملاحظة الطمأنة', 2, 'The panel under the channels. Each line break is kept.', 'اللوحة أسفل القنوات. يتم الحفاظ على فواصل الأسطر.'),
                ],
                'default_data' => PageContentData::section('contact', 'methods'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'form',
                'label_en' => 'Message Form',
                'label_ar' => 'نموذج الرسالة',
                'sort_order' => 3,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1, 'The form\'s own field labels are part of the interface and are translated by the site itself.', 'تسميات حقول النموذج جزء من واجهة الموقع ويتولى الموقع ترجمتها.'),
                    self::plainItem('body', ContentInputType::ShortText, 'Reply Note', 'ملاحظة الرد', 2),
                ],
                'default_data' => PageContentData::section('contact', 'form'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'paths',
                'label_en' => 'What Can We Help You With',
                'label_ar' => 'بماذا يمكننا مساعدتك',
                'sort_order' => 4,
                'section_items' => true,
                'item_fields' => [ContentItemFields::SUBTITLE, ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'item_icon_options' => ContentIcons::options(),
                'item_image' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                ],
                'default_data' => PageContentData::section('contact', 'paths'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'service_area',
                'label_en' => 'Service Area',
                'label_ar' => 'منطقة الخدمة',
                'sort_order' => 5,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'First Paragraph', 'الفقرة الأولى', 3),
                    self::plainItem('sub_body', ContentInputType::LongText, 'Second Paragraph', 'الفقرة الثانية', 4, 'Each line break is kept as a line break.', 'يتم الحفاظ على فواصل الأسطر كما هي.'),
                    self::plainItem('cta_text', ContentInputType::ShortText, 'Button Text', 'نص الزر', 5),
                    self::linkTarget('cta_url', 6, 'Button Link', 'رابط الزر'),
                ],
                'default_data' => PageContentData::section('contact', 'service_area'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'faq',
                'label_en' => 'Contact Questions',
                'label_ar' => 'أسئلة التواصل',
                'sort_order' => 6,
                'section_items' => true,
                'item_icon_options' => [],
                'item_image' => false,
                'item_link' => false,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1),
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 2, 'The questions themselves are the rows below. The FAQ page publishes its own, larger catalogue under FAQs.', 'الأسئلة نفسها هي الصفوف أدناه. أما صفحة الأسئلة الشائعة فتنشر قائمتها الأكبر من قسم الأسئلة الشائعة.'),
                ],
                'default_data' => PageContentData::section('contact', 'faq'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'cta',
                'label_en' => 'Closing Call To Action',
                'label_ar' => 'الدعوة الختامية',
                'sort_order' => 7,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Description', 'الوصف', 2),
                    self::plainItem('cta_text', ContentInputType::ShortText, 'Button Text', 'نص الزر', 3),
                    self::linkTarget('cta_url', 4, 'Button Link', 'رابط الزر'),
                    self::imageAlt(5),
                ],
                'default_data' => PageContentData::section('contact', 'cta'),
            ]),
        ], localeTabs: true);
    }

    /**
     * The Privacy Policy page (vtravel-design/pages/privacy-policy.vue,
     * rendered by components/LegalContentPage.vue).
     *
     * The body is seeded empty on purpose. No approved privacy policy has
     * been supplied for TheVTravel, and legal clauses are not drafted here —
     * the page renders its "Content is being prepared." state until approved
     * copy is pasted into the editor.
     */
    private static function privacyPolicy(): PageContentDefinition
    {
        return PageContentDefinition::make('privacy-policy', 'Privacy Policy', 'سياسة الخصوصية', [
            self::legalContentSection('privacy'),
        ], localeTabs: true);
    }

    /** The Terms & Conditions page — same shape and the same empty body as privacyPolicy(). */
    private static function termsAndConditions(): PageContentDefinition
    {
        return PageContentDefinition::make('terms-and-conditions', 'Terms and Conditions', 'الشروط والأحكام', [
            self::legalContentSection('terms'),
        ], localeTabs: true);
    }

    /**
     * The public "How Booking Works" page, transcribed from the implemented
     * frontend (vtravel-design/pages/how-booking-works.vue) — the hero, the
     * six-step journey, and the payment note, in the five seeded content
     * languages.
     *
     * The only page on the `localeTabs` layout so far: its editor shows one
     * tab per public locale instead of a field per language side by side
     * (see LocaleTabs). Nothing else changes — the shared, store-once
     * settings (a step's icon slug, its order, its published state) stay
     * outside the tabs.
     *
     * The six steps are `page_section_items` rows rather than fields here,
     * so each one keeps its own icon and order and an admin can add or
     * remove a step — HowBookingWorksSeeder seeds them. The step numbers
     * ("01"…"06") are not stored: the frontend derives them from row order,
     * so reordering or adding a step can never leave the numbering wrong.
     */
    private static function howBookingWorks(): PageContentDefinition
    {
        return PageContentDefinition::make('how-booking-works', 'How Booking Works', 'كيف يتم الحجز', [
            ContentSectionDefinition::make([
                'section_key' => 'hero',
                'label_en' => 'Hero',
                'label_ar' => 'القسم الرئيسي',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('subtitle', ContentInputType::ShortText, 'Eyebrow', 'النص التمهيدي', 1, 'The small line above the page title.', 'السطر الصغير فوق عنوان الصفحة.'),
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 2),
                    self::plainItem('body', ContentInputType::LongText, 'Intro Paragraph', 'الفقرة التعريفية', 3, 'Each line break is kept as a line break on wide screens.', 'يتم الحفاظ على فواصل الأسطر كما هي على الشاشات الكبيرة.'),
                    self::plainItem('image_alt', ContentInputType::ShortText, 'Hero Image Description', 'وصف صورة الغلاف', 4, 'Read out by screen readers in place of the hero photo.', 'يقرأه برنامج قارئ الشاشة بدلاً من صورة الغلاف.'),
                ],
                'default_data' => [
                    'subtitle' => [
                        'en' => 'Simple, private & personal',
                        'fr' => 'Simple, privé et personnel',
                        'de' => 'Einfach, privat und persönlich',
                        'ru' => 'Просто, конфиденциально и лично',
                        'zh' => '简单、私密、专属',
                        'uk' => 'Просто, приватно й особисто',
                    ],
                    'title' => [
                        'en' => 'How booking works',
                        'fr' => 'Comment fonctionne la réservation',
                        'de' => 'So funktioniert die Buchung',
                        'ru' => 'Как работает бронирование',
                        'zh' => '预订流程',
                        'uk' => 'Як відбувається бронювання',
                    ],
                    'body' => [
                        'en' => "Booking your private journey with TheVTravel\nis simple and flexible. You choose the experience,\nwe take care of the rest.",
                        'fr' => "Réservez votre voyage privé avec TheVTravel\nest simple et flexible. Vous choisissez l'expérience,\nnous nous occupons du reste.",
                        'de' => "Buchen Sie Ihre private Reise mit TheVTravel\nist einfach und flexibel. Sie wählen das Erlebnis,\nWir kümmern uns um den Rest.",
                        'ru' => "Бронирование частного путешествия с TheVTravel\nявляется простым и гибким. Вы выбираете опыт,\nмы позаботимся обо всем остальном.",
                        'zh' => "通过 TheVTravel 预订您的私人旅程\n简单而灵活。您选择体验，\n其余的交给我们。",
                        'uk' => "Забронювати приватну подорож із TheVTravel\nпросто й гнучко. Ви обираєте враження,\nа про решту піклуємося ми.",
                    ],
                    'image_alt' => [
                        'en' => 'A felucca sailing beside ancient temple columns on the Nile at sunset',
                        'fr' => "Une felouque naviguant à côté des colonnes d'un temple antique sur le Nil au coucher du soleil",
                        'de' => 'Eine Feluke, die bei Sonnenuntergang neben antiken Tempelsäulen auf dem Nil segelt',
                        'ru' => 'Фелюга, плывущая рядом с колоннами древнего храма по Нилу на закате',
                        'zh' => '夕阳下，一艘费卢卡帆船驶过尼罗河畔的古老神庙石柱',
                        'uk' => 'Фелюка пливе Нілом на заході сонця поблизу колон давнього храму',
                    ],
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'steps',
                'label_en' => 'Journey Steps',
                'label_ar' => 'خطوات الرحلة',
                'sort_order' => 2,
                'section_items' => true,
                'item_fields' => [ContentItemFields::ICON_UPLOAD, ContentItemFields::ICON_UPLOAD_DARK],
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Heading', 'العنوان', 1),
                ],
                'default_data' => [
                    'title' => [
                        'en' => 'Your journey in 6 easy steps',
                        'fr' => 'Votre voyage en 6 étapes faciles',
                        'de' => 'Ihre Reise in 6 einfachen Schritten',
                        'ru' => 'Ваше путешествие за 6 простых шагов',
                        'zh' => '六个简单步骤，开启您的旅程',
                        'uk' => 'Ваша подорож у 6 простих кроків',
                    ],
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'payment_note',
                'label_en' => 'Payment Note',
                'label_ar' => 'ملاحظة الدفع',
                'sort_order' => 3,
                'items' => [
                    self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 1),
                    self::plainItem('body', ContentInputType::LongText, 'Body', 'النص', 2),
                    self::plainItem('aria_label', ContentInputType::ShortText, 'Panel Description', 'وصف اللوحة', 3, 'Read out by screen readers to introduce this panel.', 'يقرأه قارئ الشاشة للتعريف بهذه اللوحة.'),
                ],
                'default_data' => [
                    'title' => [
                        'en' => 'No online payment required',
                        'fr' => 'Aucun paiement en ligne requis',
                        'de' => 'Keine Online-Zahlung erforderlich',
                        'ru' => 'Онлайн оплата не требуется',
                        'zh' => '无需在线支付',
                        'uk' => 'Онлайн-оплата не потрібна',
                    ],
                    'body' => [
                        'en' => 'Payment is taken manually at the start of your trip.',
                        'fr' => 'Le paiement est effectué manuellement au début de votre voyage.',
                        'de' => 'Die Zahlung erfolgt manuell zu Beginn Ihrer Reise.',
                        'ru' => 'Оплата производится вручную в начале поездки.',
                        'zh' => '费用将在行程开始时当面收取。',
                        'uk' => 'Оплата приймається вручну на початку поїздки.',
                    ],
                    'aria_label' => [
                        'en' => 'Payment information',
                        'fr' => 'Informations de paiement',
                        'de' => 'Zahlungsinformationen',
                        'ru' => 'Информация об оплате',
                        'zh' => '支付信息',
                        'uk' => 'Інформація про оплату',
                    ],
                ],
            ]),
        ], localeTabs: true);
    }

    /**
     * The header and footer every page shares
     * (vtravel-design/components/SiteHeader.vue and SiteFooter.vue).
     *
     * A page in Website Content whose sections are the site's chrome: the
     * header's navigation labels and button label, the site-wide button
     * words, the footer's editorial copy, its notes and its four link
     * columns. The logos, the contact addresses and the social
     * links are Settings rows, not sections — the Settings page already
     * owns them, and the public API serves them alongside these sections so
     * the frontend fetches the whole chrome in one request.
     *
     * The link columns are labels and targets, not a menu builder: the
     * routes are the application's own, and a row points at one of them.
     * The Journeys column holds only its fixed links — the destination links
     * between them are Destination records, so the catalogue and the footer
     * can never disagree about what Egypt's destinations are.
     */
    private static function shared(): PageContentDefinition
    {
        return PageContentDefinition::make('shared', 'Header & Footer', 'الهيدر والفوتر', [
            ContentSectionDefinition::make([
                'section_key' => 'header',
                'label_en' => 'Header',
                'label_ar' => 'الهيدر',
                'sort_order' => 1,
                'items' => [
                    self::plainItem('cta_text', ContentInputType::ShortText, 'Button Text', 'نص الزر', 1, 'The button at the end of the navigation. It opens the journeys catalogue.', 'الزر في نهاية شريط التنقل، ويفتح قائمة الرحلات.'),
                    self::plainItem('logo_alt', ContentInputType::ShortText, 'Logo Description', 'وصف الشعار', 2, 'Read out by screen readers in place of the logo. The logo files themselves are uploaded under Settings → General.', 'يقرأه قارئ الشاشة بدلاً من الشعار. أما ملفات الشعار نفسها فتُرفع من الإعدادات ← عام.'),
                ],
                'default_data' => PageContentData::section('shared', 'header'),
            ]),
            // The navigation's own words. The rows are labels and targets,
            // not a menu builder: the routes are the application's own, and
            // a row points at one of them. The same rows draw the desktop
            // bar and the mobile menu, so the two can never disagree.
            ContentSectionDefinition::make([
                'section_key' => 'header_nav',
                'label_en' => 'Header: Navigation Links',
                'label_ar' => 'الهيدر: روابط التنقل',
                'sort_order' => 2,
                'section_items' => true,
                // The design draws no icon beside a navigation link, and no
                // photo: a row is a word and a destination.
                'item_icon_options' => [],
                'item_image' => false,
                'items' => [],
                'default_data' => PageContentData::section('shared', 'header_nav'),
            ]),
            // The buttons the site draws outside any one page: the transfer
            // entry point that floats on every page and opens the request
            // panel, and the WhatsApp button beside it. Their words are
            // content; what they do is the frontend's, and the WhatsApp
            // address itself is a Settings row (Settings → Social).
            ContentSectionDefinition::make([
                'section_key' => 'site_buttons',
                'label_en' => 'Buttons',
                'label_ar' => 'الأزرار',
                'sort_order' => 3,
                'items' => [
                    self::plainItem('transfer_cta', ContentInputType::ShortText, 'Request a Transfer Button', 'زر طلب النقل', 1, 'The floating button on every page, and the one in the mobile menu. It opens the transfer request panel.', 'الزر العائم على كل صفحة، وكذلك الزر في قائمة الجوال. يفتح لوحة طلب النقل.'),
                    self::plainItem('whatsapp_cta', ContentInputType::ShortText, 'WhatsApp Button', 'زر واتساب', 2, 'Shown on the floating WhatsApp button and in the "Need help?" panels. The address itself is set under Settings → Social.', 'يظهر على زر واتساب العائم وفي لوحات «هل تحتاج مساعدة؟». أما العنوان نفسه فيُحدَّد من الإعدادات ← التواصل الاجتماعي.'),
                ],
                'default_data' => PageContentData::section('shared', 'site_buttons'),
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'footer_brand',
                'label_en' => 'Footer Copy',
                'label_ar' => 'نصوص الفوتر',
                'sort_order' => 4,
                'items' => [
                    self::plainItem('body', ContentInputType::LongText, 'Tagline', 'الشعار النصي', 1, 'The lines under the logo. Each line break is kept as a line break.', 'الأسطر أسفل الشعار. يتم الحفاظ على فواصل الأسطر كما هي.'),
                    self::plainItem('copyright', ContentInputType::ShortText, 'Copyright', 'حقوق النشر', 2, 'The year in front of it is the current one and is added by the site.', 'يُضيف الموقع السنة الحالية أمامه تلقائيًا.'),
                    self::plainItem('payment_note', ContentInputType::ShortText, 'Payment Note', 'ملاحظة الدفع', 3, 'Shown in the footer bar on most pages.', 'تظهر في شريط الفوتر على معظم الصفحات.'),
                    self::plainItem('booking_note', ContentInputType::ShortText, 'Booking Note', 'ملاحظة الحجز', 4, 'Shown in the footer bar on the FAQ page.', 'تظهر في شريط الفوتر على صفحة الأسئلة الشائعة.'),
                    self::plainItem('reply_note', ContentInputType::ShortText, 'Reply Note', 'ملاحظة الرد', 5, 'Shown in the footer bar on the Contact page.', 'تظهر في شريط الفوتر على صفحة اتصل بنا.'),
                ],
                'default_data' => PageContentData::section('shared', 'footer_brand'),
            ]),
            self::footerColumn('footer_journeys', 'Footer: Journeys Column', 'الفوتر: عمود الرحلات', 5, [
                self::plainItem('title', ContentInputType::ShortText, 'Column Heading', 'عنوان العمود', 1),
                ContentItemDefinition::make([
                    'key' => 'destination_limit',
                    'type' => ContentInputType::Integer,
                    'label_en' => 'Destination Links',
                    'label_ar' => 'عدد روابط الوجهات',
                    'help_en' => 'How many destinations are listed between the links below. They are Destination records, in the order set there.',
                    'help_ar' => 'عدد الوجهات التي تظهر بين الروابط أدناه. الوجهات سجلات تُدار من قسم الوجهات وبالترتيب المحدد هناك.',
                    'sort_order' => 2,
                    'settings' => ['min' => 0, 'default' => 4],
                ]),
            ]),
            self::footerColumn('footer_transfers', 'Footer: Transfers Column', 'الفوتر: عمود خدمات النقل', 6),
            self::footerColumn('footer_company', 'Footer: Company Column', 'الفوتر: عمود الشركة', 7),
            self::footerColumn('footer_help', 'Footer: Help Column', 'الفوتر: عمود المساعدة', 8),
        ], localeTabs: true);
    }

    /**
     * One footer link column: a heading and an ordered list of labels, each
     * with the route it opens. No icons — the design draws none — and the
     * rows are plain links rather than a navigation tree.
     *
     * @param  list<ContentItemDefinition>  $items  Fields above the list; defaults to the heading alone.
     */
    private static function footerColumn(string $sectionKey, string $labelEn, string $labelAr, int $sortOrder, array $items = []): ContentSectionDefinition
    {
        return ContentSectionDefinition::make([
            'section_key' => $sectionKey,
            'label_en' => $labelEn,
            'label_ar' => $labelAr,
            'sort_order' => $sortOrder,
            'section_items' => true,
            'item_icon_options' => [],
            'item_image' => false,
            'items' => $items === [] ? [self::plainItem('title', ContentInputType::ShortText, 'Column Heading', 'عنوان العمود', 1)] : $items,
            'default_data' => PageContentData::section('shared', $sectionKey),
        ]);
    }

    /**
     * A legal page's single section: its heading, an optional introduction,
     * the body itself and the date shown as "Last updated".
     *
     * The editor's toolbar is narrowed to the formatting the page actually
     * renders. The frontend sanitizes this HTML before rendering it
     * (vtravel-design/services/legalContent.js), so a button whose markup
     * would be stripped there is not offered here.
     *
     * The date is one value, not one per language: the page formats it for
     * whichever language the visitor is reading.
     */
    private static function legalContentSection(string $dataKey): ContentSectionDefinition
    {
        return ContentSectionDefinition::make([
            'section_key' => 'content',
            'label_en' => 'Content',
            'label_ar' => 'المحتوى',
            'sort_order' => 1,
            'items' => [
                self::plainItem('title', ContentInputType::ShortText, 'Title', 'العنوان', 1),
                self::plainItem('intro', ContentInputType::LongText, 'Introduction', 'المقدمة', 2, 'Optional. Shown above the body, in plain text.', 'اختياري. يظهر أعلى النص بصيغة نص عادي.'),
                ContentItemDefinition::make([
                    'key' => 'body',
                    'type' => ContentInputType::RichText,
                    'label_en' => 'Body',
                    'label_ar' => 'النص',
                    'help_en' => 'Headings, lists, links, quotes and tables are kept; anything else is removed when the page is rendered.',
                    'help_ar' => 'يتم الإبقاء على العناوين والقوائم والروابط والاقتباسات والجداول، ويُحذف ما عداها عند عرض الصفحة.',
                    'translatable' => true,
                    'sort_order' => 3,
                    'settings' => [
                        'toolbar' => [
                            ['bold', 'italic', 'underline', 'strike', 'link'],
                            ['h2', 'h3'],
                            ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
                            ['table'],
                            ['undo', 'redo'],
                        ],
                    ],
                ]),
                ContentItemDefinition::make([
                    'key' => 'updated_at',
                    'type' => ContentInputType::Date,
                    'label_en' => 'Last Updated',
                    'label_ar' => 'آخر تحديث',
                    'help_en' => 'Shown under the title. Leave it empty and no date is shown.',
                    'help_ar' => 'يظهر أسفل العنوان. اتركه فارغًا فلا يظهر أي تاريخ.',
                    'sort_order' => 4,
                ]),
            ],
            'default_data' => PageContentData::page('legal')[$dataKey]['section'],
        ]);
    }

    private static function plainItem(string $key, ContentInputType $type, string $labelEn, string $labelAr, int $sortOrder, ?string $helpEn = null, ?string $helpAr = null): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => $key,
            'type' => $type,
            'label_en' => $labelEn,
            'label_ar' => $labelAr,
            'help_en' => $helpEn,
            'help_ar' => $helpAr,
            'translatable' => true,
            'sort_order' => $sortOrder,
        ]);
    }

    /** A translatable description of the section's photo, read out in place of it. */
    private static function imageAlt(int $sortOrder): ContentItemDefinition
    {
        return self::plainItem(
            'image_alt',
            ContentInputType::ShortText,
            'Photo Description',
            'وصف الصورة',
            $sortOrder,
            'Read out by screen readers in place of the photo.',
            'يقرأه قارئ الشاشة بدلاً من الصورة.',
        );
    }

    /**
     * The optional override for a hero whose photo is part of the design
     * rather than content: the page keeps its built-in background until an
     * image is uploaded here, and then uses that instead.
     */
    private static function heroImage(int $sortOrder): ContentItemDefinition
    {
        return self::sectionImage(
            $sortOrder,
            'Hero Photo',
            'صورة الغلاف',
            'Optional. Leave this empty to keep the built-in hero photo; an image uploaded here replaces it.',
            'اختياري. اتركه فارغًا للإبقاء على صورة الغلاف الأصلية؛ الصورة التي ترفعها هنا تحل محلها.',
        );
    }

    /**
     * The section's photo. Bound to PageSection's `image` media collection by
     * the item key, so uploading, replacing or clearing it never touches the
     * section's text — and saving text never touches the photo.
     */
    private static function sectionImage(int $sortOrder, string $labelEn, string $labelAr, string $helpEn, string $helpAr): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => 'image',
            'type' => ContentInputType::Image,
            'label_en' => $labelEn,
            'label_ar' => $labelAr,
            'help_en' => $helpEn,
            'help_ar' => $helpAr,
            'sort_order' => $sortOrder,
        ]);
    }

    /**
     * Where a button goes: one of the site's own routes ("/journeys"), an
     * anchor on the same page ("#contact-form"), or a "mailto:" address.
     * Stored exactly as entered and shared across languages — a link is not
     * translated.
     */
    private static function linkTarget(string $key, int $sortOrder, string $labelEn, string $labelAr): ContentItemDefinition
    {
        return ContentItemDefinition::make([
            'key' => $key,
            'type' => ContentInputType::ShortText,
            'label_en' => $labelEn,
            'label_ar' => $labelAr,
            'help_en' => 'A route on this site ("/journeys"), an anchor ("#contact-form") or a "mailto:" address.',
            'help_ar' => 'مسار على هذا الموقع مثل "/journeys" أو مرساة مثل "#contact-form" أو عنوان بريد بصيغة "mailto:".',
            'sort_order' => $sortOrder,
        ]);
    }
}
