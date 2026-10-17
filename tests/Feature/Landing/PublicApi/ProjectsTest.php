<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/projects';

    public function test_returns_paginated_published_projects(): void
    {
        Project::factory()->count(3)->create();

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonCount(3, 'data')
            ->assertJsonStructure(['meta' => ['current_page', 'last_page', 'per_page', 'total'], 'links']);
    }

    public function test_includes_a_route_derived_from_the_slug(): void
    {
        Project::factory()->create(['slug' => 'kanun-network']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonPath('data.0.route', '/projects/kanun-network');
    }

    public function test_excludes_draft_projects(): void
    {
        Project::factory()->draft()->create();
        Project::factory()->create();

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonCount(1, 'data');
    }

    public function test_resolves_arabic_translation_from_accept_language_header(): void
    {
        Project::factory()->create([
            'title' => ['en' => 'English Title', 'ar' => 'عنوان عربي'],
        ]);

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->getJson($this->url)
            ->assertStatus(200)
            ->assertJsonPath('data.0.title', 'عنوان عربي');
    }

    public function test_defaults_to_english_without_an_accept_language_header(): void
    {
        Project::factory()->create([
            'title' => ['en' => 'English Title', 'ar' => 'عنوان عربي'],
        ]);

        $this->getJson($this->url)
            ->assertStatus(200)
            ->assertJsonPath('data.0.title', 'English Title');
    }

    public function test_filters_by_featured(): void
    {
        Project::factory()->featured()->create(['client_name' => 'Featured Client']);
        Project::factory()->create(['client_name' => 'Regular Client']);

        $response = $this->getJson($this->url.'?featured=1');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.client_name', 'Featured Client');
    }

    public function test_search_matches_client_name(): void
    {
        Project::factory()->create(['client_name' => 'Kanun Network']);
        Project::factory()->create(['client_name' => 'GIZ Platform']);

        $response = $this->getJson($this->url.'?search=Kanun');

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.client_name', 'Kanun Network');
    }

    public function test_results_are_ordered_by_sort_order(): void
    {
        Project::factory()->create(['client_name' => 'Second', 'sort_order' => 2]);
        Project::factory()->create(['client_name' => 'First', 'sort_order' => 1]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.0.client_name', 'First')
            ->assertJsonPath('data.1.client_name', 'Second');
    }

    public function test_does_not_require_authentication(): void
    {
        $this->getJson($this->url)->assertStatus(200);
    }

    public function test_per_page_is_capped_at_fifty(): void
    {
        Project::factory()->count(3)->create();

        $response = $this->getJson($this->url.'?per_page=500');

        $response->assertStatus(200)->assertJsonPath('meta.per_page', 50);
    }
}
