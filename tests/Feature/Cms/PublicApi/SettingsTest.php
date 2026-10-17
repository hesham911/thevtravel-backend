<?php

namespace Tests\Feature\Cms\PublicApi;

use App\Enums\ContentStatus;
use App\Models\ServiceCategory;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/public/settings';

    public function test_only_public_settings_are_returned(): void
    {
        Setting::factory()->create(['key' => 'public_key', 'is_public' => true, 'group' => 'general']);
        Setting::factory()->private()->create(['key' => 'private_key', 'group' => 'general']);

        $response = $this->getJson($this->url);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $allKeys = collect($response->json('data.general'))->pluck('key')->toArray();
        $this->assertContains('public_key', $allKeys);
        $this->assertNotContains('private_key', $allKeys);
    }

    public function test_settings_are_grouped_by_group(): void
    {
        Setting::factory()->inGroup('general')->create(['key' => 'site_name', 'is_public' => true]);
        Setting::factory()->inGroup('footer')->create(['key' => 'footer_copyright', 'is_public' => true]);

        $response = $this->getJson($this->url);

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'general',
                    'footer',
                ],
            ]);
    }

    public function test_private_settings_are_not_leaked(): void
    {
        Setting::factory()->private()->create(['key' => 'internal_secret', 'group' => 'internal']);

        $response = $this->getJson($this->url);

        $response->assertOk();
        $this->assertArrayNotHasKey('internal', $response->json('data'));
    }

    public function test_settings_response_has_key_value_group_fields(): void
    {
        Setting::factory()->create(['key' => 'site_name', 'value' => 'Starter Platform', 'group' => 'general', 'is_public' => true]);

        $response = $this->getJson($this->url);

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'general' => [
                        ['key', 'value', 'group'],
                    ],
                ],
            ]);
    }

    /**
     * Not a real Setting row: mirrors the published ServiceCategory records
     * so the footer's "Solution" column reads dynamic data here too, the
     * same way it does on /api/settings (see FooterSettingsSeedTest).
     */
    public function test_footer_group_includes_published_service_category_links(): void
    {
        Setting::factory()->inGroup('footer')->create(['key' => 'footer_copyright', 'is_public' => true]);

        ServiceCategory::factory()->create(['key' => 'technology-solutions', 'name' => ['en' => 'Technology Solutions', 'ar' => 'الحلول التقنية']]);
        ServiceCategory::factory()->create(['key' => 'digital-marketing', 'name' => ['en' => 'Digital Marketing', 'ar' => 'التسويق الرقمي']]);
        ServiceCategory::factory()->create(['key' => 'draft-category', 'name' => ['en' => 'Draft Category', 'ar' => 'قسم مسودة'], 'status' => ContentStatus::Draft]);

        $footer = $this->getJson($this->url)->assertOk()->json('data.footer');
        $links = collect($footer)->firstWhere('key', 'footer_solutions_links');

        $this->assertNotNull($links);
        $this->assertSame(['Technology Solutions', 'Digital Marketing'], array_column($links['value'], 'label'));
        $this->assertSame(
            ['/services?category_key=technology-solutions', '/services?category_key=digital-marketing'],
            array_column($links['value'], 'url'),
        );
    }
}
