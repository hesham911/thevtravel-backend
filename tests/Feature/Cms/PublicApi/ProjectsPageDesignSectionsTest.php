<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Project;
use App\Services\Pages\ProjectsPageCatalog;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\CmsSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\ProjectsPageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProjectsPageDesignSectionsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/public/pages/projects';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');

        $this->seed(CmsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(ProjectsPageSeeder::class);
    }

    public function test_returns_the_cms_hero_and_paginated_projects_in_the_generic_page_envelope(): void
    {
        Project::factory()->count(7)->create();

        $response = $this->getJson(self::URL)->assertOk();

        $response
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Success.')
            ->assertJsonPath('data.key', 'projects')
            ->assertJsonPath('data.sections.0.section_key', 'hero')
            ->assertJsonPath('data.sections.0.title', 'Our Work')
            ->assertJsonPath('data.sections.0.subtitle', null)
            ->assertJsonPath('data.sections.0.body', 'From technology and marketing to data and design, we provide the expertise your business needs to grow, adapt, and move forward.')
            ->assertJsonCount(6, 'data.projects.data')
            ->assertJsonPath('data.projects.meta', [
                'current_page' => 1,
                'last_page' => 2,
                'per_page' => ProjectsPageCatalog::DEFAULT_PER_PAGE,
                'total' => 7,
            ]);

        $this->assertSame(['data', 'meta', 'links'], array_keys($response->json('data.projects')));
    }

    public function test_projects_website_content_hero_exposes_only_title_and_body_fields(): void
    {
        $hero = app(ContentDefinitionRegistry::class)->forSection('projects', 'hero');

        $this->assertSame(['title', 'body'], array_map(
            fn ($item): string => $item->key,
            $hero->orderedItems(),
        ));
        $this->assertFalse($hero->usesSectionItems);
    }

    public function test_project_items_reuse_the_existing_project_resource_contract(): void
    {
        $project = Project::factory()->create([
            'client_name' => 'Kanun Network',
            'slug' => 'kanun-network',
            'title' => ['en' => 'Redefining Legal Learning', 'ar' => 'إعادة تعريف التعلم القانوني'],
            'description' => ['en' => 'A connected learning platform.', 'ar' => 'منصة تعليمية مترابطة.'],
            'external_url' => 'https://example.test/kanun',
            'is_featured' => true,
        ]);
        $project->addMedia(UploadedFile::fake()->image('kanun.png'))->toMediaCollection('cover');

        $item = $this->getJson(self::URL)->assertOk()->json('data.projects.data.0');

        $this->assertSame(
            ['id', 'client_name', 'title', 'description', 'route', 'external_url', 'is_featured', 'cover_url', 'gallery'],
            array_keys($item),
        );
        $this->assertSame('Kanun Network', $item['client_name']);
        $this->assertSame('Redefining Legal Learning', $item['title']);
        $this->assertSame('/projects/kanun-network', $item['route']);
        $this->assertSame('https://example.test/kanun', $item['external_url']);
        $this->assertStringContainsString('kanun.png', $item['cover_url']);
        $this->assertArrayNotHasKey('project_url', $item);
    }

    public function test_searches_the_actual_main_title_secondary_title_and_description_fields(): void
    {
        Project::factory()->create([
            'client_name' => 'Kanun Network',
            'title' => ['en' => 'Legal learning platform', 'ar' => 'منصة تعليم قانوني'],
            'description' => ['en' => 'Connects legal professionals.', 'ar' => 'تربط المتخصصين القانونيين.'],
        ]);
        Project::factory()->create([
            'client_name' => 'GIZ Platform',
            'title' => ['en' => 'Agricultural education', 'ar' => 'التعليم الزراعي'],
            'description' => ['en' => 'Supports sustainable irrigation.', 'ar' => 'تدعم الري المستدام.'],
        ]);

        $this->getJson(self::URL.'?search=kanun')->assertOk()
            ->assertJsonCount(1, 'data.projects.data')
            ->assertJsonPath('data.projects.data.0.client_name', 'Kanun Network');
        $this->getJson(self::URL.'?search=learning')->assertOk()
            ->assertJsonCount(1, 'data.projects.data')
            ->assertJsonPath('data.projects.data.0.client_name', 'Kanun Network');
        $this->getJson(self::URL.'?search=irrigation')->assertOk()
            ->assertJsonCount(1, 'data.projects.data')
            ->assertJsonPath('data.projects.data.0.client_name', 'GIZ Platform');
        $this->getJson(self::URL.'?search=القانونيين&lang=ar')->assertOk()
            ->assertJsonCount(1, 'data.projects.data')
            ->assertJsonPath('data.projects.data.0.client_name', 'Kanun Network');
    }

    public function test_an_unmatched_search_returns_a_valid_empty_page(): void
    {
        Project::factory()->create();

        $this->getJson(self::URL.'?search=definitely-not-existing')->assertOk()
            ->assertJsonPath('data.projects.data', [])
            ->assertJsonPath('data.projects.meta', [
                'current_page' => 1,
                'last_page' => 1,
                'per_page' => 6,
                'total' => 0,
            ]);
    }

    public function test_search_and_per_page_are_preserved_in_pagination_links(): void
    {
        Project::factory()->count(5)->create([
            'description' => ['en' => 'Shared searchable text', 'ar' => 'نص مشترك'],
        ]);

        $response = $this->getJson(self::URL.'?search=searchable&per_page=2&page=2')->assertOk();

        $response
            ->assertJsonCount(2, 'data.projects.data')
            ->assertJsonPath('data.projects.meta.current_page', 2)
            ->assertJsonPath('data.projects.meta.last_page', 3)
            ->assertJsonPath('data.projects.meta.total', 5);

        foreach (['first', 'last', 'prev', 'next'] as $link) {
            $url = $response->json("data.projects.links.{$link}");
            $this->assertStringContainsString('/api/public/pages/projects?', $url);
            $this->assertStringContainsString('search=searchable', $url);
            $this->assertStringContainsString('per_page=2', $url);
            $this->assertStringNotContainsString('/api/public/projects', $url);
        }
    }

    public function test_per_page_is_clamped_to_the_services_page_convention(): void
    {
        Project::factory()->create();

        $this->getJson(self::URL.'?per_page=500')->assertOk()
            ->assertJsonPath('data.projects.meta.per_page', ProjectsPageCatalog::MAX_PER_PAGE);
        $this->getJson(self::URL.'?per_page=0')->assertOk()
            ->assertJsonPath('data.projects.meta.per_page', 1);
        $this->getJson(self::URL.'?per_page=abc')->assertOk()
            ->assertJsonPath('data.projects.meta.per_page', ProjectsPageCatalog::DEFAULT_PER_PAGE);
    }

    public function test_only_published_non_deleted_projects_are_returned_in_dashboard_order(): void
    {
        Project::factory()->create(['client_name' => 'Second', 'sort_order' => 20]);
        Project::factory()->create(['client_name' => 'First', 'sort_order' => 10]);
        Project::factory()->draft()->create(['client_name' => 'Draft', 'sort_order' => 1]);
        Project::factory()->create(['client_name' => 'Archived', 'status' => ContentStatus::Archived, 'sort_order' => 2]);
        Project::factory()->create(['client_name' => 'Deleted', 'sort_order' => 3])->delete();

        $this->assertSame(
            ['First', 'Second'],
            array_column($this->getJson(self::URL)->assertOk()->json('data.projects.data'), 'client_name'),
        );
    }

    public function test_localizes_the_hero_and_project_resource_without_changing_its_shape(): void
    {
        Project::factory()->create([
            'client_name' => 'Kanun Network',
            'title' => ['en' => 'English secondary title', 'ar' => 'عنوان ثانوي عربي'],
            'description' => ['en' => 'English description', 'ar' => 'وصف عربي'],
        ]);

        $response = $this->getJson(self::URL.'?lang=ar')->assertOk();

        $response
            ->assertJsonPath('data.sections.0.title', 'أعمالنا')
            ->assertJsonPath('data.sections.0.subtitle', null)
            ->assertJsonPath('data.projects.data.0.title', 'عنوان ثانوي عربي')
            ->assertJsonPath('data.projects.data.0.description', 'وصف عربي');
    }

    public function test_project_media_is_eager_loaded_without_per_row_queries(): void
    {
        Project::factory()->count(7)->create();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson(self::URL)->assertOk();

        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        $projectMediaQueries = $queries->filter(fn (array $entry): bool => str_contains($entry['query'], 'from `media`')
            && str_contains($entry['query'], '`model_id` in (')
            && in_array('project', $entry['bindings'], true)
        );
        $perProjectMediaQueries = $queries->filter(fn (array $entry): bool => str_contains($entry['query'], 'from `media`')
            && str_contains($entry['query'], '`model_id` = ?')
            && in_array('project', $entry['bindings'], true)
        );

        $this->assertCount(1, $projectMediaQueries);
        $this->assertCount(0, $perProjectMediaQueries);
    }

    public function test_project_rows_are_never_read_from_page_section_items(): void
    {
        $project = Project::factory()->create(['client_name' => 'Real Project']);
        $page = Page::query()->where('key', 'projects')->firstOrFail();
        $hero = PageSection::query()->whereBelongsTo($page)->where('section_key', 'hero')->firstOrFail();

        PageSectionItem::factory()->create([
            'page_section_id' => $hero->id,
            'title' => ['en' => 'CMS Duplicate', 'ar' => 'نسخة مكررة'],
        ]);

        $response = $this->getJson(self::URL)->assertOk();

        $response->assertJsonCount(1, 'data.projects.data');
        $this->assertSame($project->id, $response->json('data.projects.data.0.id'));
        $this->assertNotContains('CMS Duplicate', array_column($response->json('data.projects.data'), 'client_name'));
    }

    public function test_hero_and_page_meta_seeding_are_idempotent_and_preserve_admin_edits(): void
    {
        $page = Page::query()->where('key', 'projects')->firstOrFail();
        $hero = PageSection::query()->whereBelongsTo($page)->where('section_key', 'hero')->firstOrFail();

        $hero->data = array_merge($hero->data, [
            'title' => ['en' => 'Admin Work', 'ar' => 'أعمال الإدارة'],
        ]);
        $hero->save();
        $page->setTranslation('meta_title', 'en', 'Admin projects title');
        $page->save();

        $this->seed(PageSectionSeeder::class);
        $this->seed(ProjectsPageSeeder::class);

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.sections.0.title', 'Admin Work')
            ->assertJsonPath('data.meta_title', 'Admin projects title');
        $this->assertSame(1, PageSection::query()->whereBelongsTo($page)->count());
    }

    public function test_home_our_work_still_uses_the_same_project_resource(): void
    {
        Project::factory()->featured()->create([
            'client_name' => 'Featured Client',
            'slug' => 'featured-client',
        ]);

        $response = $this->getJson('/api/public/pages/home')->assertOk();
        $item = collect($response->json('data.sections'))
            ->firstWhere('section_key', 'our_work')['items'][0];

        $this->assertSame(
            ['id', 'client_name', 'title', 'description', 'route', 'external_url', 'is_featured', 'cover_url', 'gallery'],
            array_keys($item),
        );
        $this->assertSame('Featured Client', $item['client_name']);
        $this->assertSame('/projects/featured-client', $item['route']);
    }
}
