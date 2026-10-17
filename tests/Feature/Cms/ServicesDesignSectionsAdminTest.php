<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Pages\WebsiteContentPageSettingsPage;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\PageSectionItem;
use App\Models\Service;
use App\Models\ServiceCategory;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Database\Seeders\ServicesPageSeeder;
use Database\Seeders\ServicesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Website Content → Services → {section} → Edit for every editorial block
 * of design/Services.png: the hero and "Ready to Build" fields are actual
 * rendered Filament inputs, the category block edits only the shared
 * "Let's Talk" button and points the admin at the Service Categories /
 * Services modules, and nothing on the page ever grows a CMS copy of the
 * categories or services.
 */
class ServicesDesignSectionsAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(PageSectionSeeder::class);
        $this->seed(ServicesSeeder::class);
        $this->seed(ServicesPageSeeder::class);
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

    private function section(string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', 'services')->firstOrFail();

        return PageSection::query()->where('page_id', $page->id)->where('section_key', $sectionKey)->firstOrFail();
    }

    private function edit(string $sectionKey): Testable
    {
        return Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section($sectionKey)->getRouteKey()])
            ->assertOk();
    }

    /** @return array<string, mixed> */
    private function apiSection(string $sectionKey, string $locale = 'en'): array
    {
        return collect($this->getJson('/api/public/pages/services?lang='.$locale)->assertOk()->json('data.sections'))
            ->firstWhere('section_key', $sectionKey);
    }

    // ── Navigation ─────────────────────────────────────────────────────────

    public function test_website_content_lists_only_the_design_sections_in_design_order(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'services'])
            ->assertOk();

        $this->assertSame(
            ['hero', 'categories', 'ready_to_build'],
            $component->instance()->getSections()->pluck('section_key')->all()
        );
    }

    public function test_page_settings_loads_the_seeded_seo_meta_and_saves_admin_edits(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'services'])
            ->assertOk()
            ->assertFormSet([
                'meta_title.en' => 'Services | Pulvent Technology & Digital Solutions',
                'meta_title.ar' => 'الخدمات | Pulvent للحلول التقنية والرقمية',
                'meta_description.en' => 'Explore Pulvent services across technology, digital marketing, data, business intelligence, design, and digital experience.',
            ]);

        $component->set('data.meta_title.en', 'Our Services | Example Site')
            ->set('data.meta_description.ar', 'وصف محدّث')
            ->call('save')
            ->assertHasNoErrors();

        $page = Page::query()->where('key', 'services')->firstOrFail();
        $this->assertSame('Our Services | Example Site', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('وصف محدّث', $page->getTranslation('meta_description', 'ar'));

        $this->seed(ServicesPageSeeder::class);

        $page->refresh();
        $this->assertSame('Our Services | Example Site', $page->getTranslation('meta_title', 'en'));
        $this->assertSame('وصف محدّث', $page->getTranslation('meta_description', 'ar'));
        $this->getJson('/api/public/pages/services')->assertJsonPath('data.meta_title', 'Our Services | Example Site');
    }

    // ── Hero ───────────────────────────────────────────────────────────────

    public function test_hero_edits_title_and_body_without_a_subtitle(): void
    {
        $this->edit('hero')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldExists('background')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormSet([
                'data.title.en' => 'Solutions That Drive Growth.',
                'data.title.ar' => 'حلول تدفع النمو.',
                'data.body.en' => 'From technology and data to design and digital marketing, we deliver integrated solutions built around your business goals.',
            ]);
    }

    public function test_saving_the_hero_publishes_title_and_body_in_both_locales(): void
    {
        $this->edit('hero')
            ->fillForm([
                'data.title.en' => 'Solutions Built for You.',
                'data.title.ar' => 'حلول مصممة لك.',
                'data.body.en' => 'A new description.',
                'data.body.ar' => 'وصف جديد.',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Solutions Built for You.', $this->apiSection('hero')['title']);
        $this->assertSame('A new description.', $this->apiSection('hero')['body']);
        $this->assertSame('حلول مصممة لك.', $this->apiSection('hero', 'ar')['title']);
        $this->assertSame('وصف جديد.', $this->apiSection('hero', 'ar')['body']);
    }

    // ── Service Categories & Services ──────────────────────────────────────

    public function test_categories_edits_only_the_shared_button_and_points_to_the_service_modules(): void
    {
        $this->edit('categories')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldExists('data.cta_text.ar')
            ->assertFormFieldExists('data.cta_url')
            ->assertFormFieldDoesNotExist('data.title.en')
            ->assertFormFieldDoesNotExist('data.subtitle.en')
            ->assertFormFieldDoesNotExist('data.body.en')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormFieldDoesNotExist('image')
            ->assertFormSet(['data.cta_text.en' => "Let's Talk", 'data.cta_text.ar' => 'لنتحدث', 'data.cta_url' => '/contact-us'])
            ->assertSee(__('admin.cms.services_categories_helper'));
    }

    public function test_saving_the_button_does_not_create_cms_copies_of_categories_or_services(): void
    {
        $this->edit('categories')
            ->fillForm(['data.cta_text.en' => 'Get a Quote', 'data.cta_text.ar' => 'اطلب عرض سعر', 'data.cta_url' => '/booking'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(0, PageSectionItem::query()->where('page_section_id', $this->section('categories')->id)->count());
        $this->assertSame(4, ServiceCategory::count());
        $this->assertSame(23, Service::count());

        $api = $this->apiSection('categories');
        $this->assertSame('Get a Quote', $api['button_text']);
        $this->assertSame('/booking', $api['button_url']);

        // This section is an editorial wrapper: its own `items` stay empty by
        // design and the four category cards are served at the page level
        // instead (see PageSectionResource::items()). Both halves are pinned
        // here, so saving the button can neither create section items nor
        // drop the real categories from the page payload.
        $this->assertSame([], $api['items']);
        $this->assertCount(
            4,
            $this->getJson('/api/public/pages/services')->assertOk()->json('data.categories'),
        );
        $this->assertSame('اطلب عرض سعر', $this->apiSection('categories', 'ar')['button_text']);
    }

    // ── Ready to Build ─────────────────────────────────────────────────────

    public function test_ready_to_build_edits_title_subtitle_body_image_and_button(): void
    {
        $this->edit('ready_to_build')
            ->assertFormFieldExists('data.title.en')
            ->assertFormFieldExists('data.title.ar')
            ->assertFormFieldExists('data.subtitle.en')
            ->assertFormFieldExists('data.subtitle.ar')
            ->assertFormFieldExists('data.body.en')
            ->assertFormFieldExists('data.body.ar')
            ->assertFormFieldExists('image')
            ->assertFormFieldExists('data.cta_text.en')
            ->assertFormFieldExists('data.cta_text.ar')
            ->assertFormFieldExists('data.cta_url')
            ->assertFormFieldDoesNotExist('items')
            ->assertFormSet([
                'data.title.en' => 'Ready to Build',
                'data.subtitle.en' => 'Something Better?',
                'data.body.en' => "Let's discuss your goals and find the right solution for your business.",
                'data.cta_text.en' => "Let's Build Together",
                'data.cta_url' => '/contact-us',
                'data.title.ar' => 'جاهز للبناء',
                'data.subtitle.ar' => 'شيئًا أفضل؟',
            ]);
    }

    public function test_saving_ready_to_build_publishes_both_headlines_and_the_button(): void
    {
        $this->edit('ready_to_build')
            ->fillForm([
                'data.subtitle.en' => 'Something Great?',
                'data.subtitle.ar' => 'شيئًا رائعًا؟',
                'data.cta_text.en' => 'Start Now',
                'data.cta_url' => '/booking',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $api = $this->apiSection('ready_to_build');
        $this->assertSame('Ready to Build', $api['title']);
        $this->assertSame('Something Great?', $api['subtitle']);
        $this->assertSame('Start Now', $api['button_text']);
        $this->assertSame('/booking', $api['button_url']);
        $this->assertSame('شيئًا رائعًا؟', $this->apiSection('ready_to_build', 'ar')['subtitle']);
    }

    public function test_replacing_the_ready_to_build_image_updates_the_api_and_keeps_a_single_file(): void
    {
        $section = $this->section('ready_to_build');
        $placeholderId = $section->getFirstMedia('image')->id;

        $this->edit('ready_to_build')
            ->fillForm(['image' => UploadedFile::fake()->image('rocket.png', 800, 600)])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertNotSame($placeholderId, $section->getFirstMedia('image')->id);
        $this->assertSame(1, $section->getMedia('image')->count());
        $this->assertSame('filament_public', $section->getFirstMedia('image')->disk);
        $this->assertStringContainsString($section->getFirstMedia('image')->file_name, $this->apiSection('ready_to_build')['media']['image']['url']);

        // A re-seed keeps the admin's upload.
        $this->seed(ServicesPageSeeder::class);
        $section->refresh();
        $this->assertSame(1, $section->getMedia('image')->count());
        $this->assertNotSame($placeholderId, $section->getFirstMedia('image')->id);
    }

    // ── Guard rails ────────────────────────────────────────────────────────

    public function test_structural_fields_are_never_exposed_on_services_forms(): void
    {
        foreach (['hero', 'categories', 'ready_to_build'] as $key) {
            $this->edit($key)
                ->assertFormFieldDoesNotExist('page_id')
                ->assertFormFieldDoesNotExist('section_key')
                ->assertFormFieldDoesNotExist('status')
                ->assertFormFieldDoesNotExist('sort_order');
        }
    }
}
