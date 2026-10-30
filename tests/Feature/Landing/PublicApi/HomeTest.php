<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Testimonial;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    /**
     * The Testimonials module was retired: journey reviews are the single
     * source of customer reviews, and a second one published alongside them
     * is exactly what that retirement removed. The records still exist —
     * this pins that they are no longer served, not that they are gone.
     */
    public function test_the_retired_testimonials_are_no_longer_published(): void
    {
        Testimonial::factory()->create(['author_name' => 'Jane Doe']);

        $response = $this->getJson($this->url)->assertStatus(200);

        $this->assertArrayNotHasKey('testimonials', $response->json('data'));
        $this->assertDatabaseHas('testimonials', ['author_name' => 'Jane Doe']);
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
