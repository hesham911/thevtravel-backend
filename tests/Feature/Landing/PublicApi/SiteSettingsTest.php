<?php

namespace Tests\Feature\Landing\PublicApi;

use App\Enums\SettingValueType;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $url = '/api/settings';

    public function test_returns_site_name_and_copyright(): void
    {
        Setting::factory()->inGroup('general')->create(['key' => 'site_name', 'value' => 'Example Site']);
        Setting::factory()->inGroup('footer')->create(['key' => 'footer_copyright', 'value' => '© All rights reserved to Example Site']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.site_name', 'Example Site')
            ->assertJsonPath('data.footer_copyright', '© All rights reserved to Example Site');
    }

    public function test_returns_null_logo_when_not_uploaded(): void
    {
        Setting::factory()->inGroup('general')->create(['key' => 'site_logo', 'value' => '']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonPath('data.site_logo_url', null);
    }

    public function test_returns_a_full_url_when_logo_is_uploaded(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');
        $path = UploadedFile::fake()->image('logo.png')->store('settings', 'public');
        Setting::factory()->inGroup('general')->create(['key' => 'site_logo', 'value' => $path]);

        $response = $this->getJson($this->url);

        $response->assertStatus(200);
        $this->assertStringContainsString($path, $response->json('data.site_logo_url'));
    }

    public function test_returns_the_logo_for_the_request_locale_as_a_plain_url(): void
    {
        Setting::factory()->inGroup('general')->create([
            'key' => 'site_logo',
            'value' => json_encode(['en' => 'settings/logo-en.png', 'fr' => 'settings/logo-ar.png']),
            'value_type' => SettingValueType::Image,
        ]);

        $english = $this->getJson($this->url.'?lang=en')->assertStatus(200)->json('data.site_logo_url');
        $supported_locale = $this->getJson($this->url.'?lang=fr')->assertStatus(200)->json('data.site_logo_url');

        $this->assertIsString($english);
        $this->assertIsString($supported_locale);
        $this->assertStringEndsWith('/storage/settings/logo-en.png', $english);
        $this->assertStringEndsWith('/storage/settings/logo-ar.png', $supported_locale);
    }

    public function test_supported_locale_logo_falls_back_to_english_when_not_uploaded(): void
    {
        Setting::factory()->inGroup('general')->create([
            'key' => 'site_logo',
            'value' => json_encode(['en' => 'settings/logo-en.png', 'fr' => null]),
            'value_type' => SettingValueType::Image,
        ]);

        $this->assertStringEndsWith(
            '/storage/settings/logo-en.png',
            $this->getJson($this->url.'?lang=fr')->assertStatus(200)->json('data.site_logo_url'),
        );
    }

    public function test_returns_social_links(): void
    {
        Setting::factory()->inGroup('social')->create(['key' => 'social_instagram', 'value' => 'https://instagram.com/example']);
        Setting::factory()->inGroup('social')->create(['key' => 'social_whatsapp', 'value' => '']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)
            ->assertJsonPath('data.social.instagram', 'https://instagram.com/example')
            ->assertJsonPath('data.social.whatsapp', null);
    }

    public function test_private_settings_are_excluded(): void
    {
        Setting::factory()->inGroup('general')->private()->create(['key' => 'site_name', 'value' => 'Secret']);

        $response = $this->getJson($this->url);

        $response->assertStatus(200)->assertJsonPath('data.site_name', null);
    }

    public function test_does_not_require_authentication(): void
    {
        $this->getJson($this->url)->assertStatus(200);
    }
}
