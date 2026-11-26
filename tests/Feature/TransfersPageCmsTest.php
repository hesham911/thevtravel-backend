<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use Database\Seeders\RolesPermissionsSeeder;
use Database\Seeders\TransfersPageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TransfersPageCmsTest extends TestCase
{
    use RefreshDatabase;

    private function prices(): PageSection
    {
        return PageSection::forPageKey('transfers')->where('section_key', 'prices')->firstOrFail();
    }

    private function admin(): Admin
    {
        $this->seed(RolesPermissionsSeeder::class);
        $admin = Admin::factory()->create(['status' => AccountStatus::Active, 'type' => AdminType::SuperAdmin]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    /** @return array<string, mixed> */
    private function publicPrices(): array
    {
        return collect($this->getJson('/api/public/pages/transfers/sections')->assertOk()->json('data.sections'))
            ->firstWhere('section_key', 'prices');
    }

    public function test_admin_can_save_preview_replace_and_remove_the_original_price_image(): void
    {
        Storage::fake('filament_public');
        $this->seed(TransfersPageSeeder::class);
        $admin = $this->admin();
        $section = $this->prices();
        $this->assertNull($this->publicPrices()['media']['image']);
        $file = UploadedFile::fake()->image('prices.png', 600, 1800);
        $original = file_get_contents($file->getRealPath());

        Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->id])
            ->fillForm(['image' => $file])->call('save')->assertHasNoFormErrors();

        $first = $section->fresh()->getFirstMedia('image');
        $this->assertNotNull($first);
        $firstUrl = $this->publicPrices()['media']['image']['url'];
        $this->assertStringContainsString('/'.$first->id.'/'.$first->file_name, $firstUrl);
        $this->assertSame($original, Storage::disk('filament_public')->get($first->getPathRelativeToRoot()));
        Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->id])
            ->assertFormSet(['image' => $first->uuid]);

        Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->id])
            ->fillForm(['image' => [UploadedFile::fake()->image('prices.png', 800, 2400)]])
            ->call('save')->assertHasNoFormErrors();

        $second = $section->fresh()->getFirstMedia('image');
        $this->assertNotSame($firstUrl, $this->publicPrices()['media']['image']['url']);
        $this->assertSame(1, $section->fresh()->getMedia('image')->count());
        Storage::disk('filament_public')->assertMissing($first->getPathRelativeToRoot());
        Storage::disk('filament_public')->assertExists($second->getPathRelativeToRoot());

        Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->id])
            ->fillForm(['image' => []])->call('save')->assertHasNoFormErrors();

        $this->assertNull($this->publicPrices()['media']['image']);
        Storage::disk('filament_public')->assertMissing($second->getPathRelativeToRoot());
    }

    public function test_price_image_upload_rejects_non_images_and_oversized_files(): void
    {
        Storage::fake('filament_public');
        $this->seed(TransfersPageSeeder::class);
        $admin = $this->admin();
        $section = $this->prices();

        Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->id])
            ->fillForm(['image' => UploadedFile::fake()->create('prices.pdf', 10, 'application/pdf')])
            ->call('save')->assertHasFormErrors(['image']);

        Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->id])
            ->fillForm(['image' => UploadedFile::fake()->image('prices.jpg')->size(config('media.max_image_size_kb') + 1)])
            ->call('save')->assertHasFormErrors(['image']);

        $this->assertNull($this->publicPrices()['media']['image']);
    }

    public function test_admin_without_content_permission_cannot_edit_price_image(): void
    {
        $this->seed(TransfersPageSeeder::class);
        $admin = Admin::factory()->create(['status' => AccountStatus::Active, 'type' => AdminType::Admin]);

        Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $this->prices()->id])
            ->assertForbidden();
    }

    public function test_localized_metadata_and_content_are_available_and_reseeding_preserves_owner_edits(): void
    {
        config(['seo.public_base_url' => 'https://thevtravel.example', 'seo.localized_urls' => true]);
        $this->seed(TransfersPageSeeder::class);

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $this->getJson('/api/public/pages/transfers?lang='.$locale)->assertOk()
                ->assertJsonPath('data.canonical_url', 'https://thevtravel.example/'.$locale.'/transfers')
                ->assertJsonPath('data.robots.index', true)
                ->assertJsonCount(6, 'data.alternates');
        }
        $this->get('/seo/sitemap')->assertOk()->assertSee('https://thevtravel.example/fr/transfers', false);

        $page = Page::where('key', 'transfers')->firstOrFail();
        $page->setTranslation('meta_title', 'en', 'Owner SEO');
        $page->forgetTranslation('meta_description', 'de');
        $page->setTranslation('meta_description', 'fr', '');
        $page->save();
        $section = $this->prices();
        $section->update(['data' => ['title' => ['en' => 'Owner prices', 'fr' => '']] + $section->data]);
        $unrelated = Page::factory()->create(['key' => 'owner-page', 'label' => 'Keep me']);

        $this->seed(TransfersPageSeeder::class);

        $this->assertSame('Owner SEO', $page->fresh()->getTranslation('meta_title', 'en'));
        $this->assertSame('', json_decode($page->fresh()->getRawOriginal('meta_description'), true)['fr']);
        $this->assertSame('Owner prices', $section->fresh()->data['title']['en']);
        $this->assertSame('', $section->fresh()->data['title']['fr']);
        $this->assertSame('Keep me', $unrelated->fresh()->label);
        $this->assertSame(3, $page->sections()->count());
    }

    public function test_unpublished_transfers_content_is_not_public(): void
    {
        $this->seed(TransfersPageSeeder::class);
        $this->prices()->update(['status' => ContentStatus::Draft]);
        $this->getJson('/api/public/pages/transfers/sections')->assertOk()->assertJsonCount(2, 'data.sections');
        Page::where('key', 'transfers')->firstOrFail()->update(['status' => ContentStatus::Draft]);
        $this->getJson('/api/public/pages/transfers/sections')->assertNotFound();
    }
}
