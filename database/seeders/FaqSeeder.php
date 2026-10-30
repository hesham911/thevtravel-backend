<?php

namespace Database\Seeders;

use App\Content\PageContentData;
use App\Enums\ContentStatus;
use App\Models\Faq;
use App\Models\FaqCategory;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Import\SeededTranslations;
use Database\Seeders\Concerns\SeedsContentIcons;
use Database\Seeders\Concerns\SeedsPageContent;
use Database\Seeders\Concerns\SeedsPageMeta;
use Illuminate\Database\Seeder;

/**
 * Seeds the public FAQ page: its Page row, its two sections (through
 * PageSectionSeeder, from WebsiteContentDefinitions), its SEO, and the
 * published question catalogue the page renders — eight categories and nine
 * questions, in the five public content languages.
 *
 * The copy is the implemented frontend's own (vtravel-design/pages/faq.vue),
 * read from database/data/pages/faq.php.
 *
 * The questions are Faq records and the filter chips are FaqCategory
 * records: the modules the dashboard already has, so there is no second copy
 * of a question anywhere. A question may be filed under several categories —
 * "What's included in the price?" answers both Journeys and During Your Trip
 * — which is what the page's chips match on. The page's own "All Questions"
 * chip is not a category: it is the unfiltered state, and the frontend owns
 * its label.
 *
 * Scoped and idempotent:
 *
 *  - A category is matched by slug, a question by slug. Either one that
 *    already exists keeps its shared settings — its icon, its order, its
 *    publication state, and which categories it is filed under: those are an
 *    administrator's to decide after the first import.
 *  - A chip's mark is uploaded artwork rather than an icon name, so a
 *    category imported before the uploads existed gains the file its slug
 *    stood for — once, and never over an admin's own upload. See
 *    Concerns\SeedsContentIcons.
 *  - A language is written once, the first time (see SeededTranslations), so
 *    an edited — or deliberately cleared — translation survives a re-run,
 *    and a row imported before a language existed gains that language on the
 *    run that introduces it.
 *  - The starter kit's own placeholder categories and their questions are
 *    taken out of publication on the first run (see STARTER_CATEGORY_SLUGS),
 *    so the page shows TheVTravel's catalogue rather than two of them. The
 *    rows and their content are kept; publishing one again brings it back.
 */
class FaqSeeder extends Seeder
{
    use SeedsContentIcons, SeedsPageContent, SeedsPageMeta;

    private const PAGE_KEY = 'faq';

    private const DATA_FILE = 'faq';

    /**
     * The starter kit's placeholder categories, which this project's
     * catalogue replaces.
     *
     * @var list<string>
     */
    private const STARTER_CATEGORY_SLUGS = ['general', 'getting-started', 'billing'];

    public function __construct(private readonly SeededTranslations $translations = new SeededTranslations) {}

    public function run(): void
    {
        app(PageSectionSeeder::class)->seedPage(app(ContentDefinitionRegistry::class), self::PAGE_KEY);

        $this->seedPageMeta(
            $this->pageByKey(self::PAGE_KEY),
            PageContentData::page(self::DATA_FILE)['meta'],
        );

        $categories = $this->seedCategories();

        $this->seedQuestions($categories);
        $this->retireStarterCatalogue();
    }

    /**
     * The filter chips, in display order.
     *
     * @return array<string, FaqCategory> slug => category
     */
    private function seedCategories(): array
    {
        $categories = [];

        foreach (PageContentData::page(self::DATA_FILE)['categories'] as $index => $data) {
            $category = FaqCategory::withTrashed()->firstWhere('slug', $data['slug']);

            if ($category === null) {
                $category = FaqCategory::create([
                    'slug' => $data['slug'],
                    'name' => $data['name'],
                    'icon' => $data['icon'],
                    'sort_order' => $index + 1,
                    'status' => ContentStatus::Published,
                ]);

                $this->translations->markCreated($category, ['name' => $data['name']]);
            } elseif ($this->translations->fillOnce($category, 'name', $data['name'])) {
                $category->save();
            }

            $this->seedContentIcon($category);

            $categories[$data['slug']] = $category;
        }

        return $categories;
    }

    /**
     * The questions, each filed under the categories it answers.
     *
     * The categories are attached when the question is created and never
     * reconciled afterwards: which chips a question belongs under is an
     * editorial decision, so adding or removing one in the dashboard sticks.
     *
     * @param  array<string, FaqCategory>  $categories
     */
    private function seedQuestions(array $categories): void
    {
        foreach (PageContentData::page(self::DATA_FILE)['faqs'] as $index => $data) {
            $faq = Faq::withTrashed()->firstWhere('slug', $data['slug']);

            if ($faq === null) {
                $faq = Faq::create([
                    'slug' => $data['slug'],
                    'question' => $data['question'],
                    'answer' => $data['answer'],
                    'sort_order' => $index + 1,
                    'status' => ContentStatus::Published,
                ]);

                $this->translations->markCreated($faq, [
                    'question' => $data['question'],
                    'answer' => $data['answer'],
                ]);

                $faq->categories()->sync(array_values(array_filter(array_map(
                    fn (string $slug): ?int => ($categories[$slug] ?? null)?->id,
                    $data['categories'],
                ))));

                continue;
            }

            $changed = $this->translations->fillOnce($faq, 'question', $data['question']);
            $changed = $this->translations->fillOnce($faq, 'answer', $data['answer']) || $changed;

            if ($changed) {
                $faq->save();
            }
        }
    }

    /**
     * Takes the starter kit's placeholder catalogue out of publication: its
     * categories, and the questions whose only categories are those. A
     * question an administrator has since filed under one of this project's
     * categories is left alone, published, where they put it.
     */
    private function retireStarterCatalogue(): void
    {
        $starter = FaqCategory::query()
            ->whereIn('slug', self::STARTER_CATEGORY_SLUGS)
            ->get();

        if ($starter->isEmpty()) {
            return;
        }

        $starterIds = $starter->pluck('id');

        Faq::query()
            ->where('status', '!=', ContentStatus::Archived)
            ->whereHas('categories', fn ($categories) => $categories->whereIn('faq_categories.id', $starterIds))
            ->whereDoesntHave('categories', fn ($categories) => $categories->whereNotIn('faq_categories.id', $starterIds))
            ->each(fn (Faq $faq) => $faq->forceFill(['status' => ContentStatus::Archived])->saveQuietly());

        $starter
            ->reject(fn (FaqCategory $category): bool => $category->status === ContentStatus::Archived)
            ->each(fn (FaqCategory $category) => $category->forceFill(['status' => ContentStatus::Archived])->saveQuietly());
    }
}
