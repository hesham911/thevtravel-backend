<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Pages\WebsiteAnalyticsReportPage;
use App\Models\Admin;
use App\Models\GoogleAnalyticsSetting;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use ReflectionClass;
use Tests\TestCase;

/**
 * The GA4 report page.
 *
 * Its job here is to degrade gracefully: an unconfigured, half-configured or
 * unreachable Analytics integration must produce a message, never an
 * exception that takes the admin panel down with it.
 */
class WebsiteAnalyticsReportPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
    }

    private function reportsAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function page(): WebsiteAnalyticsReportPage
    {
        $this->actingAs($this->reportsAdmin(), 'admin');

        return new WebsiteAnalyticsReportPage;
    }

    // ─── Access ──────────────────────────────────────────────────────────────

    public function test_an_admin_with_reports_view_can_access_the_page(): void
    {
        Livewire::actingAs($this->reportsAdmin(), 'admin')
            ->test(WebsiteAnalyticsReportPage::class)
            ->assertOk();
    }

    public function test_a_content_manager_without_reports_view_cannot_access_the_page(): void
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('content_manager');

        Livewire::actingAs($admin, 'admin')
            ->test(WebsiteAnalyticsReportPage::class)
            ->assertForbidden();
    }

    // ─── Graceful degradation ────────────────────────────────────────────────

    public function test_the_default_unconfigured_integration_reports_not_configured(): void
    {
        $this->assertSame(['configured' => false], $this->page()->getAnalyticsData());
    }

    public function test_an_enabled_integration_without_reporting_credentials_reports_not_configured(): void
    {
        GoogleAnalyticsSetting::current()->update(['enabled' => true, 'measurement_id' => 'G-ABC123']);

        $this->assertSame(['configured' => false], $this->page()->getAnalyticsData());
    }

    public function test_a_property_id_without_a_service_account_reports_not_configured(): void
    {
        GoogleAnalyticsSetting::current()->update([
            'enabled' => true,
            'property_id' => '123456789',
            'service_account_json' => null,
        ]);

        $this->assertSame(['configured' => false], $this->page()->getAnalyticsData());
    }

    public function test_a_disabled_integration_reports_not_configured_even_when_fully_credentialed(): void
    {
        GoogleAnalyticsSetting::current()->update(
            GoogleAnalyticsSetting::factory()
                ->configured()
                ->withReportingCredentials()
                ->raw(['enabled' => false]),
        );

        $this->assertSame(['configured' => false], $this->page()->getAnalyticsData());
    }

    public function test_unparseable_service_account_json_reports_invalid_credentials(): void
    {
        GoogleAnalyticsSetting::current()->update([
            'enabled' => true,
            'property_id' => '123456789',
            'service_account_json' => 'this is not json',
        ]);

        $this->assertSame(
            ['configured' => true, 'error' => 'invalid_credentials'],
            $this->page()->getAnalyticsData(),
        );
    }

    public function test_the_page_still_renders_when_the_integration_is_unconfigured(): void
    {
        Livewire::actingAs($this->reportsAdmin(), 'admin')
            ->test(WebsiteAnalyticsReportPage::class)
            ->assertOk()
            ->assertSee(__('admin.website_analytics.not_configured'));
    }

    public function test_the_page_still_renders_when_the_credentials_cannot_be_parsed(): void
    {
        GoogleAnalyticsSetting::current()->update([
            'enabled' => true,
            'property_id' => '123456789',
            'service_account_json' => 'this is not json',
        ]);

        Livewire::actingAs($this->reportsAdmin(), 'admin')
            ->test(WebsiteAnalyticsReportPage::class)
            ->assertOk()
            ->assertSee(__('admin.website_analytics.errors.invalid_credentials'));
    }

    public function test_every_error_state_the_page_can_return_has_a_translation_in_both_locales(): void
    {
        foreach (['invalid_credentials', 'fetch_failed'] as $error) {
            foreach (['en', 'ar'] as $locale) {
                $key = "admin.website_analytics.errors.{$error}";

                $this->assertNotSame($key, __($key, locale: $locale), "Missing {$locale} message for {$error}.");
            }
        }
    }

    // ─── Pagination ──────────────────────────────────────────────────────────

    public function test_rows_are_paginated_in_memory_under_their_own_page_name(): void
    {
        $rows = Collection::times(25, fn (int $n): array => ['n' => $n]);

        $paginator = $this->page()->paginate($rows, 'topPagesPage');

        $this->assertSame(25, $paginator->total());
        $this->assertCount(10, $paginator->items());
        $this->assertSame('topPagesPage', $paginator->getPageName());
    }

    // ─── The database-cache regression guard ─────────────────────────────────

    /**
     * spatie/laravel-analytics caches raw Data API responses through whichever
     * cache Repository the app resolves. With CACHE_STORE=database those
     * binary-derived bytes are rejected by MySQL ("Incorrect string value"),
     * so this page deliberately builds its own client against an in-memory
     * array store instead of going through the package's facade/singleton.
     *
     * Asserted against the source because the failure only reproduces with
     * live GA4 credentials — this keeps a later "simplification" back to the
     * facade from silently reintroducing the bug.
     */
    public function test_the_analytics_client_is_built_against_an_array_cache_store(): void
    {
        $source = file_get_contents((new ReflectionClass(WebsiteAnalyticsReportPage::class))->getFileName());

        $this->assertIsString($source);
        $this->assertStringContainsString("Cache::store('array')", $source);
    }

    public function test_the_page_does_not_use_the_analytics_facade(): void
    {
        $source = file_get_contents((new ReflectionClass(WebsiteAnalyticsReportPage::class))->getFileName());

        $this->assertIsString($source);
        $this->assertStringNotContainsString('Spatie\Analytics\Facades\Analytics', $source);
    }

    /**
     * The page must not reconfigure the package's global `analytics.*` config
     * at request time either — that is the other route back to the shared,
     * database-backed client.
     */
    public function test_the_page_does_not_mutate_the_global_analytics_config(): void
    {
        $source = file_get_contents((new ReflectionClass(WebsiteAnalyticsReportPage::class))->getFileName());

        $this->assertIsString($source);
        $this->assertStringNotContainsString('analytics.property_id', $source);
        $this->assertStringNotContainsString('analytics.service_account_credentials_json', $source);
    }
}
