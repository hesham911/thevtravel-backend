<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\LegalPagesSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Website Content → Privacy Policy and Terms & Conditions: the pages the
 * frontend renders through components/LegalContentPage.vue.
 *
 * The point of these is what is NOT here. No approved privacy policy or
 * terms have been supplied for TheVTravel, and legal clauses are not
 * drafted in a seeder: the body is seeded empty in every language, the page
 * shows its "content is being prepared" state, and the editor is there for
 * approved copy to be pasted into.
 */
class LegalPagesCmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(LegalPagesSeeder::class);
    }

    private function superAdmin(): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::SuperAdmin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function section(string $pageKey): PageSection
    {
        $page = Page::query()->where('key', $pageKey)->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', 'content')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function apiSection(string $pageKey, string $locale = 'en'): array
    {
        return collect($this->getJson("/api/public/pages/{$pageKey}/sections?lang={$locale}")->assertOk()->json('data.sections'))
            ->firstWhere('section_key', 'content');
    }

    /** @return list<array{0: string}> */
    public static function legalPages(): array
    {
        return [
            'privacy policy' => ['privacy-policy'],
            'terms and conditions' => ['terms-and-conditions'],
        ];
    }

    #[DataProvider('legalPages')]
    public function test_the_heading_is_seeded_in_five_languages_and_the_body_is_left_empty(string $pageKey): void
    {
        $data = $this->section($pageKey)->data;

        foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
            $this->assertNotEmpty($data['title'][$locale], "The {$locale} heading is missing.");
            // No approved copy exists, and none is invented here.
            $this->assertSame('', $data['body'][$locale]);
            $this->assertSame('', $data['intro'][$locale]);
        }

        $this->assertNull($data['updated_at']);
    }

    #[DataProvider('legalPages')]
    public function test_the_page_serves_its_heading_and_an_empty_body(string $pageKey): void
    {
        $section = $this->apiSection($pageKey, 'zh');

        $this->assertNotEmpty($section['title']);
        // `body` is one of the keys the public resource lifts out of `data`.
        $this->assertSame('', $section['body']);
        $this->assertNull($section['data']['updated_at']);
    }

    #[DataProvider('legalPages')]
    public function test_the_body_is_written_one_language_at_a_time_with_a_date_shared_between_them(string $pageKey): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section($pageKey)->getRouteKey()])
            ->assertOk();

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "section_content_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.data.title.{$locale}")
                ->assertFormFieldExists("{$tab}.data.intro.{$locale}")
                ->assertFormFieldExists("{$tab}.data.body.{$locale}");
        }

        // One date, not one per language: the page formats it for whichever
        // language the visitor is reading.
        $component->assertFormFieldExists('data.updated_at')
            ->assertFormFieldDoesNotExist('section_content_locales_ar.data.body.ar');
    }

    public function test_approved_copy_pasted_into_the_editor_is_what_the_page_serves(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section('privacy-policy')->getRouteKey()])
            ->fillForm([
                'data.body.en' => '<h2>Information we collect</h2><p>What you tell us when you ask about a journey.</p>',
                'data.intro.en' => 'How we handle your details.',
                'data.updated_at' => '2026-10-25',
            ])
            ->call('save')
            ->assertHasNoErrors();

        $section = $this->apiSection('privacy-policy');

        $this->assertStringContainsString('Information we collect', $section['body']);
        $this->assertSame('How we handle your details.', $section['data']['intro']);
        $this->assertSame('2026-10-25', $section['data']['updated_at']);
    }

    public function test_the_editor_offers_only_the_formatting_the_page_renders(): void
    {
        // The frontend sanitizes this HTML before rendering it, so a button
        // whose markup would be stripped there is not offered here.
        $buttons = collect(
            app(ContentDefinitionRegistry::class)
                ->forSection('privacy-policy', 'content')
                ->orderedItems()
        )
            ->firstWhere('key', 'body')
            ->settings['toolbar'];

        $flat = collect($buttons)->flatten()->all();

        $this->assertContains('bold', $flat);
        $this->assertContains('h2', $flat);
        $this->assertContains('bulletList', $flat);
        $this->assertContains('table', $flat);
        // Attachments and alignment produce markup the page strips.
        $this->assertNotContains('attachFiles', $flat);
        $this->assertNotContains('alignCenter', $flat);
    }

    public function test_reseeding_never_overwrites_approved_copy(): void
    {
        $section = $this->section('terms-and-conditions');
        $data = $section->data;
        $data['body']['en'] = '<p>Our approved terms.</p>';
        $section->update(['data' => $data]);

        $this->seed(LegalPagesSeeder::class);

        $this->assertSame('<p>Our approved terms.</p>', $section->fresh()->data['body']['en']);
    }

    #[DataProvider('legalPages')]
    public function test_the_page_carries_seo_metadata_and_its_public_path(string $pageKey): void
    {
        $page = Page::query()->where('key', $pageKey)->firstOrFail();

        foreach (['en', 'fr', 'de', 'ru', 'zh'] as $locale) {
            $this->assertNotEmpty($page->getTranslation('meta_title', $locale, false));
            $this->assertNotEmpty($page->getTranslation('meta_description', $locale, false));
        }

        $this->assertSame('/'.$pageKey, $page->getTranslation('public_path', 'en'));
    }
}
