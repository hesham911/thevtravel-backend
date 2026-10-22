<?php

namespace Tests\Feature\Landing;

use App\Models\Page;
use App\Models\PageSection;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingContentCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_is_served_from_cache_until_its_page_section_is_saved_again(): void
    {
        $page = Page::query()->firstOrCreate(['key' => 'home'], ['label' => 'Home']);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'data' => ['title' => ['en' => 'Original', 'ar' => 'أصلي']],
        ]);

        $this->getJson('/api/home')->assertJsonPath('data.hero.title', 'Original');

        // Bypasses Eloquent events on purpose, to prove the second response
        // below comes from the cache rather than a lucky re-query.
        PageSection::query()->whereKey($section->id)->update(['data' => ['title' => ['en' => 'Bypassed the cache', 'ar' => 'تجاوز الكاش']]]);

        $this->getJson('/api/home')->assertJsonPath('data.hero.title', 'Original');
    }

    public function test_saving_a_page_section_invalidates_the_home_cache(): void
    {
        $page = Page::query()->firstOrCreate(['key' => 'home'], ['label' => 'Home']);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'hero',
            'data' => ['title' => ['en' => 'Original', 'ar' => 'أصلي']],
        ]);

        $this->getJson('/api/home')->assertJsonPath('data.hero.title', 'Original');

        $section->update(['data' => ['title' => ['en' => 'Updated', 'ar' => 'محدث']]]);

        $this->getJson('/api/home')->assertJsonPath('data.hero.title', 'Updated');
    }

    public function test_saving_a_setting_invalidates_the_settings_cache(): void
    {
        $setting = Setting::factory()->create(['key' => 'site_name', 'value' => 'Original', 'group' => 'general']);

        $this->getJson('/api/settings')->assertJsonPath('data.site_name', 'Original');

        $setting->update(['value' => 'Updated']);

        $this->getJson('/api/settings')->assertJsonPath('data.site_name', 'Updated');
    }
}
