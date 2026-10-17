<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\TeamMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AboutUsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/about-us';

    private function makeSection(string $sectionKey, array $data = []): PageSection
    {
        $page = Page::query()->firstOrCreate(['key' => 'about-us'], ['label' => 'About Us', 'status' => ContentStatus::Published]);

        return PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => $sectionKey,
            'data' => $data,
        ]);
    }

    public function test_returns_hero_and_who_we_are_content_localized(): void
    {
        $this->makeSection('hero', ['title' => ['en' => 'English Hero', 'ar' => 'عنوان عربي']]);
        $this->makeSection('who_we_are', ['title' => ['en' => 'Who are we?', 'ar' => 'من نحن؟']]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.hero.title', 'English Hero')
            ->assertJsonPath('data.who_we_are.title', 'Who are we?');
    }

    public function test_who_we_are_includes_message_and_vision_cards(): void
    {
        $section = $this->makeSection('who_we_are');
        PageSectionItem::factory()->create(['page_section_id' => $section->id, 'title' => ['en' => 'Our Message', 'ar' => 'رسالتنا'], 'sort_order' => 1]);
        PageSectionItem::factory()->create(['page_section_id' => $section->id, 'title' => ['en' => 'Our Vision', 'ar' => 'رؤيتنا'], 'sort_order' => 2]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.who_we_are.items.0.title', 'Our Message')
            ->assertJsonPath('data.who_we_are.items.1.title', 'Our Vision');
    }

    public function test_stats_items_are_included(): void
    {
        $section = $this->makeSection('stats');
        PageSectionItem::factory()->create(['page_section_id' => $section->id, 'title' => ['en' => '150+', 'ar' => '+150'], 'description' => ['en' => 'Projects Delivered', 'ar' => 'مشروع'], 'sort_order' => 1]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.stats.items.0.title', '150+')
            ->assertJsonPath('data.stats.items.0.description', 'Projects Delivered');
    }

    public function test_includes_published_team_members_ordered(): void
    {
        TeamMember::factory()->create(['name' => 'Second', 'sort_order' => 2]);
        TeamMember::factory()->create(['name' => 'First', 'sort_order' => 1]);
        TeamMember::factory()->draft()->create(['name' => 'Hidden']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonCount(2, 'data.team')
            ->assertJsonPath('data.team.0.name', 'First')
            ->assertJsonPath('data.team.1.name', 'Second');
    }

    public function test_does_not_require_authentication(): void
    {
        $this->getJson($this->url)->assertStatus(200);
    }
}
