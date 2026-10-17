<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\ContentStatus;
use App\Models\Page;
use App\Models\PageSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TermsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/terms-and-conditions';

    public function test_returns_localized_content(): void
    {
        $page = Page::factory()->create(['key' => 'terms-and-conditions']);
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'content',
            'data' => [
                'title' => ['en' => 'Terms and Conditions', 'ar' => 'الشروط والأحكام'],
                'body' => ['en' => 'English body', 'ar' => 'نص عربي'],
            ],
        ]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.title', 'Terms and Conditions')
            ->assertJsonPath('data.body', 'English body');

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->getJson($this->url)
            ->assertJsonPath('data.title', 'الشروط والأحكام')
            ->assertJsonPath('data.body', 'نص عربي');
    }

    public function test_returns_404_when_page_does_not_exist(): void
    {
        $this->getJson($this->url)->assertStatus(404);
    }

    public function test_ignores_draft_sections(): void
    {
        $page = Page::factory()->create(['key' => 'terms-and-conditions']);
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'content',
            'status' => ContentStatus::Draft,
        ]);

        $this->getJson($this->url)->assertStatus(404);
    }

    public function test_does_not_require_authentication(): void
    {
        $page = Page::factory()->create(['key' => 'terms-and-conditions']);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'content']);

        $this->getJson($this->url)->assertStatus(200);
    }
}
