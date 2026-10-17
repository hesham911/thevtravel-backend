<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\ContentStatus;
use App\Models\JobPosting;
use App\Models\Page;
use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\JobsPageSeeder;
use Database\Seeders\PageSectionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/jobs — the page-level title/content/meta of the Jobs listing come
 * from the single `jobs` Website Content page, while the paginated job list
 * keeps its established data/meta/links envelope and JobPosting query.
 */
class JobsListingPageTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/jobs';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PageSectionSeeder::class);
        $this->seed(JobsPageSeeder::class);
    }

    public function test_returns_the_seeded_listing_page_fields_next_to_the_existing_envelope(): void
    {
        JobPosting::factory()->count(2)->create();

        $response = $this->getJson(self::URL)->assertOk();

        $response
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Success.')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('page.title', 'Join Our Team')
            ->assertJsonPath('page.content', "We're always looking for talented people who want to build meaningful digital products. Explore our open roles and find where you fit.")
            ->assertJsonPath('page.meta_title', 'Careers | Join the Pulvent Team')
            ->assertJsonPath('page.meta_description', 'Explore open roles at Pulvent across design, engineering, marketing and data, and apply to join our team.')
            ->assertJsonPath('meta.total', 2);

        $this->assertSame(['success', 'message', 'data', 'meta', 'links', 'page'], array_keys($response->json()));
        $this->assertSame(['title', 'content', 'meta_title', 'meta_description'], array_keys($response->json('page')));
        $this->assertSame(['current_page', 'last_page', 'per_page', 'total'], array_keys($response->json('meta')));
        $this->assertSame(['first', 'last', 'prev', 'next'], array_keys($response->json('links')));
    }

    public function test_listing_page_fields_are_localized(): void
    {
        $this->getJson(self::URL.'?lang=ar')->assertOk()
            ->assertJsonPath('page.title', 'انضم إلى فريقنا')
            ->assertJsonPath('page.content', 'نبحث دائمًا عن مواهب ترغب في بناء منتجات رقمية ذات أثر. استكشف وظائفنا المتاحة واعثر على مكانك بيننا.')
            ->assertJsonPath('page.meta_title', 'الوظائف | انضم إلى فريق Pulvent')
            ->assertJsonPath('page.meta_description', 'استكشف الوظائف المتاحة في Pulvent في التصميم والهندسة والتسويق والبيانات وقدّم للانضمام إلى فريقنا.');

        $this->getJson(self::URL.'?lang=en')->assertOk()
            ->assertJsonPath('page.title', 'Join Our Team');
    }

    public function test_exactly_one_jobs_page_exists_and_none_per_job_posting(): void
    {
        JobPosting::factory()->count(3)->create();

        $this->getJson(self::URL)->assertOk();

        $this->assertSame(1, Page::query()->where('key', 'jobs')->count());
        $this->assertSame(0, Page::query()->where('key', 'like', 'jobs/%')->count());
        $this->assertSame(0, Page::query()->whereIn('key', JobPosting::query()->pluck('slug'))->count());

        $hero = app(ContentDefinitionRegistry::class)->forSection('jobs', 'hero');
        $this->assertSame(['title', 'body'], array_map(fn ($item): string => $item->key, $hero->orderedItems()));
        $this->assertFalse($hero->usesSectionItems);
    }

    public function test_admin_edits_to_hero_and_meta_survive_reseeding(): void
    {
        $page = Page::query()->where('key', 'jobs')->firstOrFail();
        $hero = PageSection::query()->whereBelongsTo($page)->where('section_key', 'hero')->firstOrFail();

        $hero->data = array_merge($hero->data, [
            'title' => ['en' => 'Admin Careers', 'ar' => 'وظائف الإدارة'],
            'body' => ['en' => 'Admin body', 'ar' => 'نص الإدارة'],
        ]);
        $hero->save();
        $page->setTranslation('meta_title', 'en', 'Admin meta title');
        $page->setTranslation('meta_description', 'en', 'Admin meta description');
        $page->save();

        $this->seed(PageSectionSeeder::class);
        $this->seed(JobsPageSeeder::class);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('page.title', 'Admin Careers')
            ->assertJsonPath('page.content', 'Admin body')
            ->assertJsonPath('page.meta_title', 'Admin meta title')
            ->assertJsonPath('page.meta_description', 'Admin meta description');

        $this->getJson(self::URL.'?lang=ar')->assertOk()
            ->assertJsonPath('page.title', 'وظائف الإدارة')
            ->assertJsonPath('page.meta_title', 'الوظائف | انضم إلى فريق Pulvent');

        $this->assertSame(1, PageSection::query()->whereBelongsTo($page)->count());
    }

    public function test_blank_page_meta_falls_back_to_the_hero_title_and_trimmed_body(): void
    {
        $page = Page::query()->where('key', 'jobs')->firstOrFail();
        $page->forceFill(['meta_title' => null, 'meta_description' => null])->save();

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('page.meta_title', 'Join Our Team')
            ->assertJsonPath('page.meta_description', "We're always looking for talented people who want to build meaningful digital products. Explore our open roles and find where you fit.");
    }

    public function test_unpublished_or_missing_page_yields_null_page_fields_but_jobs_still_list(): void
    {
        JobPosting::factory()->create();
        Page::query()->where('key', 'jobs')->update(['status' => ContentStatus::Draft]);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('page', ['title' => null, 'content' => null, 'meta_title' => null, 'meta_description' => null]);

        $page = Page::query()->where('key', 'jobs')->firstOrFail();
        PageSection::query()->whereBelongsTo($page)->forceDelete();
        $page->forceDelete();

        $this->getJson(self::URL)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('page.title', null);
    }

    public function test_unpublished_hero_falls_back_to_the_page_label(): void
    {
        $page = Page::query()->where('key', 'jobs')->firstOrFail();
        PageSection::query()->whereBelongsTo($page)->update(['status' => ContentStatus::Draft]);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('page.title', 'Jobs')
            ->assertJsonPath('page.content', null)
            ->assertJsonPath('page.meta_title', 'Careers | Join the Pulvent Team');
    }

    public function test_page_content_never_comes_from_a_job_posting_and_the_job_query_is_unchanged(): void
    {
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Backend Developer', 'ar' => 'أ']]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring Frontend Developer', 'ar' => 'ب']]);
        JobPosting::factory()->create(['title' => ['en' => 'Hiring UI/UX Designer', 'ar' => 'ج']]);
        JobPosting::factory()->closed()->create(['title' => ['en' => 'Hiring QA Developer', 'ar' => 'د']]);

        $response = $this->getJson(self::URL.'?search=developer&per_page=1&page=2')->assertOk();

        $response
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('page.title', 'Join Our Team');

        $this->assertStringContainsString('/api/jobs?', $response->json('links.first'));
        $this->assertNotContains($response->json('page.title'), JobPosting::query()->get()->map->getTranslation('title', 'en')->all());
    }

    public function test_job_card_shape_is_unchanged(): void
    {
        JobPosting::factory()->create();

        $this->assertSame(
            ['id', 'slug', 'title', 'location', 'work_type', 'employment_type', 'short_description', 'applicants_count', 'posted_at'],
            array_keys($this->getJson(self::URL)->assertOk()->json('data.0')),
        );
    }
}
