<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServicesTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/services';

    public function test_returns_published_categories_with_nested_services(): void
    {
        $category = ServiceCategory::factory()->create([
            'name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
            'sort_order' => 1,
        ]);

        Service::factory()->create([
            'service_category_id' => $category->id,
            'title' => ['en' => 'Web & Mobile Development', 'ar' => 'تطوير الويب والموبايل'],
            'sort_order' => 1,
        ]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.name', 'Technology Solutions')
            ->assertJsonPath('data.0.services.0.title', 'Web & Mobile Development');
    }

    public function test_resolves_arabic_translation_from_accept_language_header(): void
    {
        $category = ServiceCategory::factory()->create([
            'name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
        ]);

        Service::factory()->create([
            'service_category_id' => $category->id,
            'title' => ['en' => 'Web & Mobile Development', 'ar' => 'تطوير الويب والموبايل'],
        ]);

        $response = $this->withHeaders(['Accept-Language' => 'ar'])->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.0.name', 'الحلول التقنية')
            ->assertJsonPath('data.0.services.0.title', 'تطوير الويب والموبايل');
    }

    public function test_excludes_draft_categories(): void
    {
        ServiceCategory::factory()->draft()->create(['name' => ['en' => 'Hidden Category', 'ar' => 'فئة مخفية']]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonCount(0, 'data');
    }

    public function test_excludes_draft_services_within_a_published_category(): void
    {
        $category = ServiceCategory::factory()->create();
        Service::factory()->draft()->create(['service_category_id' => $category->id]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonCount(0, 'data.0.services');
    }

    public function test_categories_are_ordered_by_sort_order(): void
    {
        ServiceCategory::factory()->create(['name' => ['en' => 'Second', 'ar' => 'الثاني'], 'sort_order' => 2]);
        ServiceCategory::factory()->create(['name' => ['en' => 'First', 'ar' => 'الأول'], 'sort_order' => 1]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.0.name', 'First')
            ->assertJsonPath('data.1.name', 'Second');
    }

    public function test_does_not_require_authentication(): void
    {
        $this->getJson($this->url)->assertStatus(200);
    }

    public function test_service_includes_features_and_cta_link(): void
    {
        $category = ServiceCategory::factory()->create();
        Service::factory()->create([
            'service_category_id' => $category->id,
            'features' => ['en' => ['Feature One', 'Feature Two'], 'ar' => ['ميزة واحدة', 'ميزة اثنين']],
            'cta_link' => 'https://example.test/talk',
        ]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.0.services.0.features', ['Feature One', 'Feature Two'])
            ->assertJsonPath('data.0.services.0.cta_link', 'https://example.test/talk');
    }

    public function test_status_enum_never_leaks_into_the_response(): void
    {
        $category = ServiceCategory::factory()->create(['status' => ContentStatus::Published]);
        Service::factory()->create(['service_category_id' => $category->id]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonMissingPath('data.0.status')
            ->assertJsonMissingPath('data.0.services.0.status');
    }
}
