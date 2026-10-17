<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\SettingValueType;
use App\Filament\Pages\SettingsPage;
use App\Models\Admin;
use App\Models\Setting;
use App\Support\Settings\CompanyPortfolio;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The Company Portfolio PDF setting on the Site Settings page: a code-defined,
 * non-public document setting stored on the private disk.
 */
class CompanyPortfolioSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function statePath(): string
    {
        return 'setting_'.CompanyPortfolio::KEY;
    }

    // ─── The field itself ────────────────────────────────────────────────────

    public function test_the_portfolio_field_is_rendered_without_a_database_row(): void
    {
        $this->assertDatabaseMissing('settings', ['key' => CompanyPortfolio::KEY]);

        $page = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->assertOk()
            ->assertSee(__('admin.cms.settings_keys.'.CompanyPortfolio::KEY))
            ->assertFormSet([$this->statePath() => null]);

        $general = $page->instance()->getGroupedSettings()['general'];

        $this->assertTrue($general->contains('key', CompanyPortfolio::KEY));
    }

    public function test_saving_without_a_portfolio_does_not_insert_an_empty_row(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->call('save');

        $this->assertDatabaseMissing('settings', ['key' => CompanyPortfolio::KEY]);
    }

    // ─── Uploading ───────────────────────────────────────────────────────────

    public function test_a_pdf_can_be_uploaded_and_is_stored_privately(): void
    {
        $disk = Storage::fake(CompanyPortfolio::DISK);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm([$this->statePath() => UploadedFile::fake()->create('portfolio.pdf', 64, 'application/pdf')])
            ->call('save')
            ->assertHasNoFormErrors();

        $created = Setting::query()->where('key', CompanyPortfolio::KEY)->sole();

        $this->assertSame(SettingValueType::File, $created->value_type);
        $this->assertSame('general', $created->group);
        $this->assertFalse($created->is_public);
        $this->assertStringStartsWith(CompanyPortfolio::DIRECTORY.'/', $created->value);
        $this->assertTrue($disk->exists($created->value));
        $this->assertSame($created->value, CompanyPortfolio::storedPath());
    }

    public function test_a_non_pdf_upload_is_rejected(): void
    {
        Storage::fake(CompanyPortfolio::DISK);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            ->fillForm([$this->statePath() => UploadedFile::fake()->image('brochure.png')])
            ->call('save')
            ->assertHasFormErrors([$this->statePath()]);

        $this->assertDatabaseMissing('settings', ['key' => CompanyPortfolio::KEY]);
    }

    // ─── Replacing ───────────────────────────────────────────────────────────

    public function test_replacing_the_portfolio_swaps_the_path_and_leaves_other_settings_alone(): void
    {
        $disk = Storage::fake(CompanyPortfolio::DISK);
        $disk->put(CompanyPortfolio::DIRECTORY.'/old.pdf', 'old pdf');

        $existing = Setting::factory()->create([
            'key' => CompanyPortfolio::KEY,
            'value' => CompanyPortfolio::DIRECTORY.'/old.pdf',
            'value_type' => SettingValueType::File,
            'group' => 'general',
            'is_public' => false,
        ]);
        $unrelated = Setting::factory()->create([
            'key' => 'site_name',
            'value' => 'Example Site',
            'value_type' => SettingValueType::String,
            'group' => 'general',
            'is_public' => true,
        ]);
        $unrelatedUpdatedAt = $unrelated->updated_at;

        $this->travel(5)->minutes();

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(SettingsPage::class)
            // The currently configured file prefills the input, so the admin
            // sees what is live before replacing it.
            ->assertFormSet([$this->statePath() => CompanyPortfolio::DIRECTORY.'/old.pdf'])
            // A single-file upload drops the current file before accepting the
            // new one; fillForm() would otherwise stack both in the field's
            // state, which the real widget never does.
            ->set('data.'.$this->statePath(), [])
            ->fillForm([$this->statePath() => UploadedFile::fake()->create('new-portfolio.pdf', 64, 'application/pdf')])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $existing->fresh();

        $this->assertNotSame(CompanyPortfolio::DIRECTORY.'/old.pdf', $fresh->value);
        $this->assertTrue($disk->exists($fresh->value));
        $this->assertSame(1, Setting::query()->where('key', CompanyPortfolio::KEY)->count());

        $freshUnrelated = $unrelated->fresh();
        $this->assertSame('Example Site', $freshUnrelated->value);
        $this->assertEquals($unrelatedUpdatedAt->timestamp, $freshUnrelated->updated_at->timestamp);
    }

    // ─── Never published ─────────────────────────────────────────────────────

    public function test_the_portfolio_is_not_exposed_by_the_public_settings_endpoints(): void
    {
        Setting::factory()->create([
            'key' => CompanyPortfolio::KEY,
            'value' => CompanyPortfolio::DIRECTORY.'/portfolio.pdf',
            'value_type' => SettingValueType::File,
            'group' => 'general',
            'is_public' => false,
        ]);

        foreach (['/api/public/settings', '/api/settings'] as $url) {
            $body = $this->getJson($url)->assertOk()->getContent();

            $this->assertStringNotContainsString(CompanyPortfolio::KEY, $body);
            $this->assertStringNotContainsString('portfolio.pdf', $body);
        }
    }
}
