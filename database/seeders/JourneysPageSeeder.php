<?php

namespace Database\Seeders;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Import\SeededTranslations;
use Database\Seeders\Concerns\SeedsIconImages;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Seeds the editorial copy around the journey catalogue — the words a
 * journey record does not own:
 *
 *  - the /journeys page: its Page row, its hero section and its SEO;
 *  - the home page's four journey sections (hero, featured journeys, why
 *    travel with us, popular destinations) and the four "why travel with
 *    us" cards.
 *
 * The copy is the implemented frontend's own (vtravel-design's
 * pages/journeys/index.vue, pages/index.vue and data/homeContent.js); the
 * French, German and Russian wording is the frontend's existing
 * translation table, so nothing already written is re-translated, and
 * Simplified Chinese is new.
 *
 * Scoped and idempotent: it touches these sections and nothing else,
 * creates a card only while its slot is empty, and writes a language once,
 * the first time (see SeededTranslations) — so an admin's edits, including
 * a field deliberately cleared, survive a re-run.
 *
 * Neither hero's photo is seeded. Both are CSS backgrounds with a light and
 * a dark variant that the design switches between; one uploaded file would
 * serve both themes and lose that. The upload field is there, and an image
 * put in it overrides the built-in pair — see the field's own help text.
 */
class JourneysPageSeeder extends Seeder
{
    use SeedsIconImages;
    use SeedsPageMeta;

    private const JOURNEYS_PAGE_KEY = 'journeys';

    private const HOME_PAGE_KEY = 'home';

    public function __construct(private readonly SeededTranslations $translations = new SeededTranslations) {}

    public function run(): void
    {
        $registry = app(ContentDefinitionRegistry::class);
        $sectionSeeder = app(PageSectionSeeder::class);

        $sectionSeeder->seedPage($registry, self::JOURNEYS_PAGE_KEY);
        $sectionSeeder->seedPage($registry, self::HOME_PAGE_KEY);

        $this->seedJourneysPageMeta();
        $this->seedWhyTravelCards();
    }

    /**
     * Page-level SEO for GET /api/public/pages/journeys, and the public
     * path the sitemap and canonical URL are built from. Written for
     * English only: the frontend serves every language at the same route,
     * so one hreflang alternate per locale would point five alternates at
     * one URL.
     */
    private function seedJourneysPageMeta(): void
    {
        $page = Page::query()->where('key', self::JOURNEYS_PAGE_KEY)->firstOrFail();

        $this->seedPageMeta($page, [
            'meta_title' => [
                'en' => 'All Journeys | TheVTravel',
                'fr' => 'Tous les voyages | TheVTravel',
                'de' => 'Alle Reisen | TheVTravel',
                'ru' => 'Все путешествия | TheVTravel',
                'zh' => '全部旅程 | TheVTravel',
                'uk' => 'Усі подорожі | TheVTravel',
            ],
            'meta_description' => [
                'en' => 'Handpicked private experiences across Egypt. You choose the date, we take care of the rest. Browse journeys by destination and interest.',
                'fr' => 'Expériences privées triées sur le volet à travers l’Égypte. Vous choisissez la date, nous nous occupons du reste. Parcourez les voyages par destination et par centre d’intérêt.',
                'de' => 'Handverlesene private Erlebnisse in ganz Ägypten. Sie wählen das Datum, wir kümmern uns um den Rest. Entdecken Sie Reisen nach Reiseziel und Interesse.',
                'ru' => 'Отобранный частный опыт по всему Египту. Вы выбираете дату, мы позаботимся обо всем остальном. Выбирайте путешествия по направлению и интересам.',
                'zh' => '精心甄选的埃及私人体验。您选择日期，其余的交给我们。按目的地与兴趣浏览旅程。',
                'uk' => 'Ретельно відібрані приватні враження по всьому Єгипту. Ви обираєте дату, а про решту піклуємося ми. Переглядайте подорожі за напрямком та інтересом.',
            ],
            'public_path' => ['en' => '/journeys'],
        ]);
    }

    /**
     * The home page's "Why travel with us" cards. The card's mark is an
     * uploaded file: `icon` names the artwork each card starts with (people,
     * map, calendar, headset) and SeedsIconImages attaches the committed SVG
     * for whichever slug the row carries, only while the row has no icon of
     * its own — so an admin's own upload is never replaced.
     */
    private function seedWhyTravelCards(): void
    {
        $section = $this->homeSection('why_travel');

        $cards = [
            [
                'icon' => 'people',
                'title' => [
                    'en' => 'Private & personal',
                    'fr' => 'Privé et personnalisé',
                    'de' => 'Privat und persönlich',
                    'ru' => 'Только для вас',
                    'zh' => '私密而专属',
                    'uk' => 'Приватно й особисто',
                ],
                'description' => [
                    'en' => 'Travel with your own companions, at your own pace.',
                    'fr' => 'Voyagez avec vos propres compagnons, à votre rythme.',
                    'de' => 'Reisen Sie mit Ihren eigenen Begleitern in Ihrem eigenen Tempo.',
                    'ru' => 'Путешествуйте со своими спутниками в своем собственном темпе.',
                    'zh' => '与您的同行者一起，按自己的节奏出行。',
                    'uk' => 'Подорожуйте у власній компанії та у власному ритмі.',
                ],
            ],
            [
                'icon' => 'map',
                'title' => [
                    'en' => 'Local knowledge',
                    'fr' => 'Connaissance locale',
                    'de' => 'Lokales Wissen',
                    'ru' => 'Местные знания',
                    'zh' => '本地洞见',
                    'uk' => 'Місцеві знання',
                ],
                'description' => [
                    'en' => 'Discover Egypt with guides who know its places and stories.',
                    'fr' => "Découvrez l'Égypte avec des guides qui connaissent ses lieux et ses histoires.",
                    'de' => 'Entdecken Sie Ägypten mit Führern, die seine Orte und Geschichten kennen.',
                    'ru' => 'Откройте для себя Египет с гидами, которые знают его места и истории.',
                    'zh' => '在熟悉当地风土与故事的向导陪同下探索埃及。',
                    'uk' => 'Відкривайте Єгипет із гідами, які знають його місця та історії.',
                ],
            ],
            [
                'icon' => 'calendar',
                'title' => [
                    'en' => 'Flexible planning',
                    'fr' => 'Planification flexible',
                    'de' => 'Flexible Planung',
                    'ru' => 'Гибкое планирование',
                    'zh' => '灵活规划',
                    'uk' => 'Гнучке планування',
                ],
                'description' => [
                    'en' => 'Share your dates and interests. We help shape your journey.',
                    'fr' => 'Partagez vos dates et vos intérêts. Nous vous aidons à façonner votre voyage.',
                    'de' => 'Teilen Sie Ihre Daten und Interessen mit. Wir helfen Ihnen, Ihre Reise zu gestalten.',
                    'ru' => 'Поделитесь своими датами и интересами. Мы помогаем сформировать ваше путешествие.',
                    'zh' => '告诉我们您的日期与兴趣，我们帮您规划行程。',
                    'uk' => 'Поділіться своїми датами та інтересами. Ми допоможемо сформувати вашу подорож.',
                ],
            ],
            [
                'icon' => 'headset',
                'title' => [
                    'en' => 'Support when needed',
                    'fr' => 'Accompagnement en cas de besoin',
                    'de' => 'Unterstützung bei Bedarf',
                    'ru' => 'Поддержка, когда это необходимо',
                    'zh' => '随时提供支持',
                    'uk' => 'Підтримка, коли потрібно',
                ],
                'description' => [
                    'en' => 'A real person helps with your questions and plans.',
                    'fr' => 'Une vraie personne vous aide avec vos questions et vos projets.',
                    'de' => 'Eine echte Person hilft Ihnen bei Ihren Fragen und Plänen.',
                    'ru' => 'Реальный человек помогает с вашими вопросами и планами.',
                    'zh' => '由真人为您解答疑问、协助规划。',
                    'uk' => 'Жива людина допоможе з вашими запитаннями та планами.',
                ],
            ],
        ];

        foreach ($cards as $index => $card) {
            $this->seedCard($section, $index + 1, $card);
        }
    }

    /**
     * @param  array{icon: string, title: array<string, string>, description: array<string, string>}  $card
     */
    private function seedCard(PageSection $section, int $sortOrder, array $card): void
    {
        $item = PageSectionItem::query()
            ->where('page_section_id', $section->id)
            ->where('sort_order', $sortOrder)
            ->first();

        if ($item === null) {
            $created = PageSectionItem::create([
                'page_section_id' => $section->id,
                'sort_order' => $sortOrder,
                'title' => $card['title'],
                'description' => $card['description'],
                'icon' => $card['icon'],
                'status' => ContentStatus::Published,
            ]);

            $created->setRelation('pageSection', $section);

            $this->translations->markCreated($created, [
                'title' => $card['title'],
                'description' => $card['description'],
            ]);
            $this->seedIconImage($created, $card['icon']);

            return;
        }

        $changed = $this->translations->fillOnce($item, 'title', $card['title']);
        $changed = $this->translations->fillOnce($item, 'description', $card['description']) || $changed;

        if ($changed) {
            $item->save();
        }

        $item->setRelation('pageSection', $section);
        $this->seedIconImage($item, $card['icon']);
    }

    private function homeSection(string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', self::HOME_PAGE_KEY)->firstOrFail();

        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }
}
