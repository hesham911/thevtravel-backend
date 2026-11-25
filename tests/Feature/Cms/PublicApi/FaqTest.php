<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Faq;
use App\Models\FaqCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The published question catalogue the FAQ page reads.
 *
 * `faq-categories` serves the page's filter chips; `faqs` serves one entry
 * per question, each naming every category it belongs to. A question may
 * answer more than one chip, which is why the questions are flat rather
 * than nested under a category: grouped, a two-category question would be
 * sent twice and the page's unfiltered state would list it twice.
 */
class FaqTest extends TestCase
{
    use RefreshDatabase;

    private string $categoriesUrl = '/api/public/faq-categories';

    private string $faqsUrl = '/api/public/faqs';

    /** @param  list<FaqCategory>  $categories */
    private function question(array $attributes, array $categories = []): Faq
    {
        $faq = Faq::factory()->create($attributes);

        $faq->categories()->attach(collect($categories)->pluck('id')->all());

        return $faq;
    }

    // ── Categories ────────────────────────────────────────────────────────────

    public function test_faq_categories_endpoint_returns_published_categories(): void
    {
        FaqCategory::factory()->count(2)->create(['status' => ContentStatus::Published]);
        FaqCategory::factory()->create(['status' => ContentStatus::Archived]);

        $response = $this->getJson($this->categoriesUrl);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertCount(2, $response->json('data'));
    }

    public function test_faq_categories_hides_archived(): void
    {
        FaqCategory::factory()->create(['status' => ContentStatus::Archived]);

        $response = $this->getJson($this->categoriesUrl);

        $response->assertOk();
        $this->assertCount(0, $response->json('data'));
    }

    public function test_a_category_carries_the_icon_its_chip_draws(): void
    {
        FaqCategory::factory()->create([
            'slug' => 'payments',
            'icon' => 'card',
            'status' => ContentStatus::Published,
        ]);

        $this->getJson($this->categoriesUrl)
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'payments')
            ->assertJsonPath('data.0.icon', 'card');
    }

    public function test_faq_categories_localization(): void
    {
        FaqCategory::factory()->create([
            'name' => ['en' => 'General', 'fr' => 'عام'],
            'status' => ContentStatus::Published,
        ]);

        $arResponse = $this->getJson($this->categoriesUrl.'?lang=fr');
        $enResponse = $this->getJson($this->categoriesUrl.'?lang=en');

        $arResponse->assertJsonPath('data.0.name', 'عام');
        $enResponse->assertJsonPath('data.0.name', 'General');
    }

    // ── Questions ─────────────────────────────────────────────────────────────

    public function test_questions_are_served_flat_with_the_categories_they_belong_to(): void
    {
        $journeys = FaqCategory::factory()->create(['slug' => 'journeys', 'sort_order' => 1, 'status' => ContentStatus::Published]);
        $during = FaqCategory::factory()->create(['slug' => 'during', 'sort_order' => 2, 'status' => ContentStatus::Published]);

        $this->question(['slug' => 'included', 'sort_order' => 1, 'status' => ContentStatus::Published], [$journeys, $during]);

        $response = $this->getJson($this->faqsUrl)->assertOk();

        $this->assertCount(1, $response->json('data'));
        $response->assertJsonPath('data.0.slug', 'included')
            ->assertJsonPath('data.0.categories', ['journeys', 'during']);
    }

    public function test_a_question_is_returned_once_under_each_of_its_categories(): void
    {
        $first = FaqCategory::factory()->create(['slug' => 'before', 'sort_order' => 1, 'status' => ContentStatus::Published]);
        $second = FaqCategory::factory()->create(['slug' => 'other', 'sort_order' => 2, 'status' => ContentStatus::Published]);

        $this->question(['slug' => 'insurance', 'status' => ContentStatus::Published], [$first, $second]);

        foreach (['before', 'other'] as $slug) {
            $filtered = $this->getJson($this->faqsUrl.'?category='.$slug)->assertOk();

            $this->assertCount(1, $filtered->json('data'));
            $filtered->assertJsonPath('data.0.slug', 'insurance');
        }

        // …and once, not twice, when nothing is filtered.
        $this->assertCount(1, $this->getJson($this->faqsUrl)->assertOk()->json('data'));
    }

    public function test_the_category_filter_matches_nothing_it_does_not_know(): void
    {
        $category = FaqCategory::factory()->create(['slug' => 'booking', 'status' => ContentStatus::Published]);
        $this->question(['status' => ContentStatus::Published], [$category]);

        // A filter that silently stops filtering is worse than an empty list.
        $this->assertCount(0, $this->getJson($this->faqsUrl.'?category=nonsense')->assertOk()->json('data'));
    }

    public function test_an_archived_question_is_not_served(): void
    {
        $category = FaqCategory::factory()->create(['status' => ContentStatus::Published]);
        $this->question(['status' => ContentStatus::Archived], [$category]);
        $this->question(['status' => ContentStatus::Published], [$category]);

        $this->assertCount(1, $this->getJson($this->faqsUrl)->assertOk()->json('data'));
    }

    public function test_a_question_filed_under_an_archived_category_does_not_list_it(): void
    {
        $published = FaqCategory::factory()->create(['slug' => 'journeys', 'sort_order' => 1, 'status' => ContentStatus::Published]);
        $archived = FaqCategory::factory()->create(['slug' => 'retired', 'sort_order' => 2, 'status' => ContentStatus::Archived]);

        $this->question(['status' => ContentStatus::Published], [$published, $archived]);

        $this->getJson($this->faqsUrl)
            ->assertOk()
            ->assertJsonPath('data.0.categories', ['journeys']);

        $this->assertCount(0, $this->getJson($this->faqsUrl.'?category=retired')->assertOk()->json('data'));
    }

    public function test_questions_are_served_in_the_order_an_admin_arranged_them(): void
    {
        $category = FaqCategory::factory()->create(['status' => ContentStatus::Published]);
        $this->question(['slug' => 'second', 'sort_order' => 2, 'status' => ContentStatus::Published], [$category]);
        $this->question(['slug' => 'first', 'sort_order' => 1, 'status' => ContentStatus::Published], [$category]);

        $this->getJson($this->faqsUrl)
            ->assertOk()
            ->assertJsonPath('data.0.slug', 'first')
            ->assertJsonPath('data.1.slug', 'second');
    }

    public function test_faqs_localization(): void
    {
        $category = FaqCategory::factory()->create(['status' => ContentStatus::Published]);

        $this->question([
            'question' => ['en' => 'What is this?', 'fr' => 'ما هذا؟'],
            'answer' => ['en' => 'This.', 'fr' => 'هذا.'],
            'status' => ContentStatus::Published,
        ], [$category]);

        $this->getJson($this->faqsUrl.'?lang=fr')->assertJsonPath('data.0.question', 'ما هذا؟');
        $this->getJson($this->faqsUrl.'?lang=en')->assertJsonPath('data.0.question', 'What is this?');
    }
}
