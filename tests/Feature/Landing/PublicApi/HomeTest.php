<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Project;
use App\Models\ServiceCategory;
use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HomeTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/home';

    private function makeHomeSection(string $sectionKey, array $data = []): PageSection
    {
        $page = Page::query()->firstOrCreate(['key' => 'home'], ['label' => 'Home', 'status' => ContentStatus::Published]);

        return PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => $sectionKey,
            'data' => $data,
        ]);
    }

    public function test_returns_hero_content_localized(): void
    {
        $this->makeHomeSection('hero', [
            'title' => ['en' => 'English Hero', 'ar' => 'عنوان عربي'],
            'primary_cta_text' => ['en' => "Let's Build", 'ar' => 'لنبدأ البناء'],
        ]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.hero.title', 'English Hero')
            ->assertJsonPath('data.hero.primary_cta_text', "Let's Build");
    }

    public function test_hero_subtitle_title_and_body_are_independent_localized_fields(): void
    {
        $this->makeHomeSection('hero', [
            'subtitle' => ['en' => 'Where', 'ar' => 'حيث'],
            'title' => ['en' => 'Ideas Become Digital Impact', 'ar' => 'تتحول الأفكار إلى تأثير رقمي'],
            'body' => ['en' => 'English description', 'ar' => 'وصف عربي'],
        ]);

        $this->getJson($this->url)
            ->assertStatus(200)
            ->assertJsonPath('data.hero.subtitle', 'Where')
            ->assertJsonPath('data.hero.title', 'Ideas Become Digital Impact')
            ->assertJsonPath('data.hero.body', 'English description');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson($this->url)
            ->assertStatus(200)
            ->assertJsonPath('data.hero.subtitle', 'حيث')
            ->assertJsonPath('data.hero.title', 'تتحول الأفكار إلى تأثير رقمي')
            ->assertJsonPath('data.hero.body', 'وصف عربي');
    }

    public function test_services_includes_the_our_services_intro_text(): void
    {
        $this->makeHomeSection('our_services', [
            'title' => ['en' => 'Our Services', 'ar' => 'خدماتنا'],
            'subtitle' => ['en' => 'English subtitle', 'ar' => 'عنوان فرعي عربي'],
        ]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.services.title', 'Our Services')
            ->assertJsonPath('data.services.subtitle', 'English subtitle');
    }

    public function test_hero_slider_is_derived_from_service_categories(): void
    {
        $category = ServiceCategory::factory()->create([
            'key' => 'technology-solutions',
            'name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
            'sort_order' => 1,
        ]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.hero_slider.0.id', $category->id)
            ->assertJsonPath('data.hero_slider.0.title', 'Technology Solutions')
            ->assertJsonPath('data.hero_slider.0.route', '/services/technology-solutions')
            ->assertJsonPath('data.hero_slider.0.image_url', null);
    }

    public function test_hero_slider_exposes_the_category_image_and_arabic_title(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $category = ServiceCategory::factory()->create([
            'key' => 'digital-marketing',
            'name' => ['en' => 'Digital Marketing', 'ar' => 'التسويق الرقمي'],
        ]);
        $category->addMedia(UploadedFile::fake()->image('digital-marketing.png'))->toMediaCollection('image');

        $response = $this->withHeaders(['Accept-Language' => 'ar'])->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.hero_slider.0.title', 'التسويق الرقمي')
            ->assertJsonPath('data.hero_slider.0.route', '/services/digital-marketing');

        $this->assertStringStartsWith('http', $response->json('data.hero_slider.0.image_url'));
        $this->assertStringContainsString('digital-marketing.png', $response->json('data.hero_slider.0.image_url'));
    }

    public function test_hero_slider_prefers_the_dedicated_hero_image_over_the_legacy_image(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $category = ServiceCategory::factory()->create(['key' => 'digital-marketing']);
        $category->addMedia(UploadedFile::fake()->image('legacy.png'))->toMediaCollection('image');
        $category->addMedia(UploadedFile::fake()->image('hero.png'))->toMediaCollection(ServiceCategory::MEDIA_HERO_IMAGE);

        $slide = $this->getJson($this->url)->assertOk()->json('data.hero_slider.0');

        // Both the legacy field and the semantic slot resolve to the hero image.
        $this->assertStringContainsString('hero.png', $slide['image_url']);
        $this->assertStringContainsString('hero.png', $slide['images']['hero_image']);
        $this->assertNull($slide['images']['vector']);
        $this->assertSame(['hero_image', 'vector'], array_keys($slide['images']), 'The technology-banner slider slots are not category images.');

        // The card/services list keeps the legacy image_url unchanged.
        $categoryPayload = $this->getJson($this->url)->assertOk()->json('data.services.categories.0');
        $this->assertStringContainsString('legacy.png', $categoryPayload['image_url']);
        $this->assertStringContainsString('hero.png', $categoryPayload['images']['hero_image']);
    }

    public function test_hero_slider_reflects_category_updates_and_unpublishing_without_a_separate_record(): void
    {
        $category = ServiceCategory::factory()->create(['name' => ['en' => 'Old Name', 'ar' => 'الاسم القديم']]);

        $this->getJson($this->url)->assertJsonPath('data.hero_slider.0.title', 'Old Name');

        $category->update(['name' => ['en' => 'New Name', 'ar' => 'الاسم الجديد']]);
        $this->getJson($this->url)->assertJsonPath('data.hero_slider.0.title', 'New Name');

        $category->update(['status' => ContentStatus::Draft]);
        $this->getJson($this->url)->assertJsonCount(0, 'data.hero_slider');
    }

    public function test_hero_slider_is_ordered_and_excludes_draft_categories(): void
    {
        ServiceCategory::factory()->create(['name' => ['en' => 'Second', 'ar' => 'الثاني'], 'sort_order' => 2]);
        ServiceCategory::factory()->create(['name' => ['en' => 'First', 'ar' => 'الأول'], 'sort_order' => 1]);
        ServiceCategory::factory()->draft()->create(['name' => ['en' => 'Hidden', 'ar' => 'مخفي']]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data.hero_slider')
            ->assertJsonPath('data.hero_slider.0.title', 'First')
            ->assertJsonPath('data.hero_slider.1.title', 'Second');
    }

    public function test_technology_banner_is_an_array_of_slides(): void
    {
        $section = $this->makeHomeSection('technology_banner');
        PageSectionItem::factory()->create([
            'page_section_id' => $section->id,
            'title' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية'],
        ]);
        PageSectionItem::factory()->draft()->create(['page_section_id' => $section->id]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data.technology_banner')
            ->assertJsonPath('data.technology_banner.0.title', 'Technology Solutions');
    }

    public function test_draft_section_items_are_excluded(): void
    {
        $section = $this->makeHomeSection('partners');
        PageSectionItem::factory()->create(['page_section_id' => $section->id]);
        PageSectionItem::factory()->draft()->create(['page_section_id' => $section->id]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonCount(1, 'data.partners.items');
    }

    public function test_services_categories_includes_published_categories_with_subservices(): void
    {
        $category = ServiceCategory::factory()->create(['name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية']]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.services.categories.0.name', 'Technology Solutions')
            ->assertJsonPath('data.services.categories.0.id', $category->id);
    }

    public function test_our_work_includes_the_intro_text_and_only_featured_projects(): void
    {
        $this->makeHomeSection('our_work', [
            'title' => ['en' => 'Our Work', 'ar' => 'أعمالنا'],
            'subtitle' => ['en' => 'English subtitle', 'ar' => 'عنوان فرعي عربي'],
        ]);
        Project::factory()->featured()->create(['client_name' => 'Featured Client']);
        Project::factory()->create(['client_name' => 'Non-Featured Client']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.our_work.title', 'Our Work')
            ->assertJsonPath('data.our_work.subtitle', 'English subtitle')
            ->assertJsonCount(1, 'data.our_work.projects')
            ->assertJsonPath('data.our_work.projects.0.client_name', 'Featured Client');
    }

    public function test_includes_published_testimonials(): void
    {
        Testimonial::factory()->create(['author_name' => 'Jane Doe']);
        Testimonial::factory()->draft()->create(['author_name' => 'Hidden Author']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonCount(1, 'data.testimonials')
            ->assertJsonPath('data.testimonials.0.author_name', 'Jane Doe');
    }

    public function test_missing_section_resolves_to_null_without_error(): void
    {
        // No 'cta_banner' section seeded at all.
        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonPath('data.cta_banner', null);
    }

    public function test_does_not_require_authentication(): void
    {
        $this->getJson($this->url)->assertStatus(200);
    }
}
