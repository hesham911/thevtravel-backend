<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Localization\PublicLocales;
use Database\Seeders\Concerns\SeedsIconImages;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Seeds the public "How Booking Works" page: its Page row, its three
 * sections (through PageSectionSeeder, from WebsiteContentDefinitions) and
 * the six journey-step cards, in the six public content languages. The
 * copy is the implemented frontend's own
 * (vtravel-design/pages/how-booking-works.vue); the French, German and
 * Russian wording is the frontend's existing translation table, so nothing
 * already written is re-translated, and Simplified Chinese is new.
 *
 * Scoped and idempotent: it touches only this page's rows, never truncates
 * and never calls another page's seeder.
 *
 *  - A step row is created only while its slot (section + sort_order) is
 *    empty, so an admin-edited card is never recreated or overwritten.
 *  - On an existing row, only languages that have no value at all are
 *    filled in, so a translation an admin has edited — or deliberately
 *    cleared to a blank string — survives a re-run, and a row seeded before
 *    Chinese existed simply gains Chinese.
 *  - A step's icon is an uploaded file. `icon` names the artwork each step
 *    starts with (search, booking-calendar, person, chat, checklist, pin)
 *    and SeedsIconImages attaches the committed SVG for whichever slug the
 *    row carries, only while the row has no icon of its own — so an admin's
 *    own upload is never replaced and a re-run adds no duplicate.
 */
class HowBookingWorksSeeder extends Seeder
{
    use SeedsIconImages;
    use SeedsPageMeta;

    private const PAGE_KEY = 'how-booking-works';

    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), self::PAGE_KEY);

        $page = Page::query()->where('key', self::PAGE_KEY)->firstOrFail();

        $this->seedMeta($page);
        $this->seedSteps($page);
    }

    /**
     * Page-level SEO for GET /api/public/pages/how-booking-works, and the
     * public path the sitemap and canonical URL are built from. The path is
     * written for English only: the frontend serves every language at the
     * same route (the language is a visitor preference, not a URL segment),
     * so advertising one hreflang alternate per locale would point five
     * alternates at one URL.
     */
    private function seedMeta(Page $page): void
    {
        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'How Booking Works | TheVTravel',
                'fr' => 'Comment fonctionne la réservation | TheVTravel',
                'de' => 'So funktioniert die Buchung | TheVTravel',
                'ru' => 'Как работает бронирование | TheVTravel',
                'zh' => '预订流程 | TheVTravel',
                'uk' => 'Як відбувається бронювання | TheVTravel',
            ],
            'meta_description' => [
                'en' => 'Booking your private journey with TheVTravel is simple and flexible: explore journeys, request your date, and we take care of the rest. No online payment required.',
                'fr' => 'Réserver votre voyage privé avec TheVTravel est simple et flexible : découvrez les voyages, demandez votre date, nous nous occupons du reste. Aucun paiement en ligne requis.',
                'de' => 'Ihre private Reise mit TheVTravel zu buchen ist einfach und flexibel: Reisen entdecken, Datum anfragen, den Rest übernehmen wir. Keine Online-Zahlung erforderlich.',
                'ru' => 'Забронировать частное путешествие с TheVTravel просто и удобно: выберите маршрут, укажите дату, остальное мы возьмём на себя. Онлайн-оплата не требуется.',
                'zh' => '通过 TheVTravel 预订私人旅程简单而灵活：浏览旅程、提交日期，其余的交给我们。无需在线支付。',
                'uk' => 'Забронювати приватну подорож із TheVTravel просто й гнучко: обирайте подорож, надсилайте запит на дату, а про решту піклуємося ми. Онлайн-оплата не потрібна.',
            ],
            'public_path' => ['en' => '/how-booking-works'],
        ]);
    }

    /**
     * The six journey cards. `icon` names the artwork the step starts with,
     * shared across languages and stored once; the number badge ("01"…"06")
     * is not stored at all — the page derives it from row order.
     */
    private function seedSteps(Page $page): void
    {
        $section = $this->sectionOrFail($page, 'steps');

        $steps = [
            [
                'icon' => 'search',
                'title' => [
                    'en' => 'Explore journeys',
                    'fr' => 'Découvrir les voyages',
                    'de' => 'Reisen entdecken',
                    'ru' => 'Открыть путешествия',
                    'zh' => '探索旅程',
                    'uk' => 'Переглянути подорожі',
                ],
                'description' => [
                    'en' => 'Browse our handpicked private experiences across Egypt and find the one that inspires you.',
                    'fr' => "Parcourez nos expériences privées triées sur le volet à travers l'Égypte et trouvez celle qui vous inspire.",
                    'de' => 'Stöbern Sie in unseren handverlesenen privaten Erlebnissen in ganz Ägypten und finden Sie das, das Sie inspiriert.',
                    'ru' => 'Просмотрите наши тщательно подобранные частные впечатления по всему Египту и найдите тот, который вас вдохновит.',
                    'zh' => '浏览我们在埃及各地精心挑选的私人体验，找到最能打动您的那一个。',
                    'uk' => 'Перегляньте наші ретельно відібрані приватні враження по всьому Єгипту й знайдіть те, яке вас натхне.',
                ],
            ],
            [
                'icon' => 'booking-calendar',
                'title' => [
                    'en' => 'Request your date & details',
                    'fr' => 'Demandez votre date et vos détails',
                    'de' => 'Fordern Sie Ihr Datum und Ihre Details an',
                    'ru' => 'Запросите дату и детали',
                    'zh' => '提交日期与出行需求',
                    'uk' => 'Надішліть запит із датою та деталями',
                ],
                'description' => [
                    'en' => 'Choose your preferred date, number of travelers and any special requests.',
                    'fr' => 'Choisissez votre date préférée, le nombre de voyageurs et toute demande particulière.',
                    'de' => 'Wählen Sie Ihr Wunschdatum, die Anzahl der Reisenden und eventuelle Sonderwünsche.',
                    'ru' => 'Выберите предпочитаемую дату, количество путешественников и особые пожелания.',
                    'zh' => '选择您心仪的日期、出行人数以及任何特殊要求。',
                    'uk' => 'Виберіть бажану дату, кількість мандрівників та особливі побажання.',
                ],
            ],
            [
                'icon' => 'person',
                'title' => [
                    'en' => 'We confirm availability',
                    'fr' => 'Nous confirmons la disponibilité',
                    'de' => 'Wir bestätigen die Verfügbarkeit',
                    'ru' => 'Мы подтверждаем наличие',
                    'zh' => '我们确认可预订情况',
                    'uk' => 'Ми підтверджуємо наявність місць',
                ],
                'description' => [
                    'en' => 'We check availability and send you a personalized confirmation.',
                    'fr' => 'Nous vérifions la disponibilité et vous envoyons une confirmation personnalisée.',
                    'de' => 'Wir prüfen die Verfügbarkeit und senden Ihnen eine personalisierte Bestätigung.',
                    'ru' => 'Мы проверяем наличие мест и высылаем вам персонализированное подтверждение.',
                    'zh' => '我们会核实可预订情况，并向您发送专属确认信息。',
                    'uk' => 'Ми перевіряємо наявність місць і надсилаємо вам персональне підтвердження.',
                ],
            ],
            [
                'icon' => 'chat',
                'title' => [
                    'en' => 'We get in touch with you',
                    'fr' => 'Nous prenons contact avec vous',
                    'de' => 'Wir nehmen Kontakt zu Ihnen auf',
                    'ru' => 'Мы свяжемся с вами',
                    'zh' => '我们与您取得联系',
                    'uk' => 'Ми зв’язуємося з вами',
                ],
                'description' => [
                    'en' => 'Our travel expert contacts you via WhatsApp to finalize the details.',
                    'fr' => 'Notre expert en voyages vous contacte via WhatsApp pour finaliser les détails.',
                    'de' => 'Unser Reiseexperte kontaktiert Sie per WhatsApp, um die Details festzulegen.',
                    'ru' => 'Наш эксперт по путешествиям свяжется с вами через WhatsApp, чтобы уточнить детали.',
                    'zh' => '我们的旅行顾问会通过 WhatsApp 与您联系，敲定出行细节。',
                    'uk' => 'Наш експерт з подорожей зв’яжеться з вами у WhatsApp, щоб узгодити останні деталі.',
                ],
            ],
            [
                'icon' => 'checklist',
                'title' => [
                    'en' => 'You’re all set!',
                    'fr' => 'Vous êtes prêt !',
                    'de' => 'Sie sind bereit!',
                    'ru' => 'Все готово!',
                    'zh' => '一切就绪！',
                    'uk' => 'Усе готово!',
                ],
                'description' => [
                    'en' => 'Once everything is confirmed, your journey is ready to go.',
                    'fr' => 'Une fois que tout est confirmé, votre voyage est prêt à démarrer.',
                    'de' => 'Sobald alles bestätigt ist, kann Ihre Reise beginnen.',
                    'ru' => 'Как только все будет подтверждено, ваше путешествие будет готово к отправке.',
                    'zh' => '所有细节确认后，您的旅程便准备就绪。',
                    'uk' => 'Коли все підтверджено, ваша подорож готова до початку.',
                ],
            ],
            [
                'icon' => 'pin',
                'title' => [
                    'en' => 'Enjoy your journey',
                    'fr' => 'Profitez de votre voyage',
                    'de' => 'Genießen Sie Ihre Reise',
                    'ru' => 'Наслаждайтесь путешествием',
                    'zh' => '尽享您的旅程',
                    'uk' => 'Насолоджуйтеся подорожжю',
                ],
                'description' => [
                    'en' => 'Relax and enjoy your private experience. We take care of everything.',
                    'fr' => 'Détendez-vous et profitez de votre expérience privée. Nous nous occupons de tout.',
                    'de' => 'Entspannen Sie sich und genießen Sie Ihr privates Erlebnis. Wir kümmern uns um alles.',
                    'ru' => 'Расслабьтесь и наслаждайтесь личным опытом. Мы позаботимся обо всем.',
                    'zh' => '放松心情，享受您的专属体验，一切都由我们打理。',
                    'uk' => 'Розслабтеся й насолоджуйтеся приватною подорожжю. Ми піклуємося про все.',
                ],
            ],
        ];

        foreach ($steps as $index => $step) {
            $this->seedStep($section, $index + 1, $step);
        }
    }

    /**
     * @param  array{icon: string, title: array<string, string>, description: array<string, string>}  $step
     */
    private function seedStep(PageSection $section, int $sortOrder, array $step): void
    {
        $item = PageSectionItem::query()
            ->where('page_section_id', $section->id)
            ->where('sort_order', $sortOrder)
            ->first();

        if ($item === null) {
            $created = PageSectionItem::create([
                'page_section_id' => $section->id,
                'sort_order' => $sortOrder,
                'title' => $step['title'],
                'description' => $step['description'],
                'icon' => $step['icon'],
                'status' => ContentStatus::Published,
            ]);

            $created->setRelation('pageSection', $section);
            $this->seedIconImage($created, $step['icon']);

            return;
        }

        $this->fillMissingTranslations($item, 'title', $step['title']);
        $this->fillMissingTranslations($item, 'description', $step['description']);

        if ($item->isDirty()) {
            $item->save();
        }

        $item->setRelation('pageSection', $section);
        $this->seedIconImage($item, $step['icon']);
    }

    /**
     * Writes a language only while the row has no value for it at all —
     * `false` on getTranslation() disables the fallback, so an English-only
     * row reports Chinese as missing rather than reporting English twice.
     *
     * @param  array<string, string>  $translations
     */
    private function fillMissingTranslations(PageSectionItem $item, string $attribute, array $translations): void
    {
        foreach (PublicLocales::content() as $locale) {
            if (! array_key_exists($locale, $translations)) {
                continue;
            }

            if ($item->hasTranslation($attribute, $locale)) {
                continue;
            }

            $item->setTranslation($attribute, $locale, $translations[$locale]);
        }
    }

    private function sectionOrFail(Page $page, string $sectionKey): PageSection
    {
        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }
}
