<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The navbar brand: the uploaded site logo when there is one, otherwise the
 * Site Name from Site Settings, otherwise the app name.
 */
class AdminPanelBrandTest extends TestCase
{
    use RefreshDatabase;

    private function panel(): Panel
    {
        return Filament::getPanel('admin');
    }

    public function test_the_site_logo_is_used_when_one_is_uploaded(): void
    {
        Storage::fake('public');
        Setting::factory()->inGroup('general')->create(['key' => 'site_logo', 'value' => 'logos/site.png']);
        Setting::factory()->inGroup('general')->create(['key' => 'site_name', 'value' => 'Example Site']);

        $this->assertStringContainsString('logos/site.png', (string) $this->panel()->getBrandLogo());
    }

    public function test_the_site_name_setting_is_the_brand_when_no_logo_is_uploaded(): void
    {
        Setting::factory()->inGroup('general')->create(['key' => 'site_logo', 'value' => '']);
        Setting::factory()->inGroup('general')->create(['key' => 'site_name', 'value' => 'Example Site']);

        $this->assertNull($this->panel()->getBrandLogo());
        $this->assertSame('Example Site', (string) $this->panel()->getBrandName());
    }

    public function test_the_app_name_is_the_last_resort_when_the_site_name_is_blank(): void
    {
        Setting::factory()->inGroup('general')->create(['key' => 'site_name', 'value' => '']);

        $this->assertSame(config('app.name'), (string) $this->panel()->getBrandName());
    }

    public function test_the_app_name_is_the_last_resort_when_no_site_name_setting_exists(): void
    {
        $this->assertSame(config('app.name'), (string) $this->panel()->getBrandName());
    }
}
