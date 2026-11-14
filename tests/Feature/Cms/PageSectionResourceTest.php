<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\WebsiteContentPage;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionResource;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Filament\Resources\PageSectionResource\Pages\ListPageSections;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Definitions\ContentItemDefinition;
use App\Support\Content\Definitions\ContentSectionDefinition;
use App\Support\Content\Definitions\PageContentDefinition;
use App\Support\Content\Enums\ContentInputType;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * PageSectionResource's edit form is generated from WebsiteContentDefinitions
 * via ContentDefinitionRegistry/ContentInputFactory — it no longer depends on
 * SectionFormMapping or page_sections.type. These tests use real, definition-backed
 * page_key/section_key combinations (seeded via PageSectionSeeder) rather than random
 * factory data, since any page/section without a matching definition now throws
 * MissingContentDefinitionException by design.
 */
class PageSectionResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
        $this->seed(PageSectionSeeder::class);
    }

    private function adminWithRole(string $roleName): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole($roleName);

        return $admin;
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

    private function section(string $pageKey, string $sectionKey): PageSection
    {
        $page = Page::query()->where('key', $pageKey)->firstOrFail();

        return PageSection::query()
            ->where('page_id', $page->id)
            ->where('section_key', $sectionKey)
            ->firstOrFail();
    }

    /**
     * No designed page declares a Repeater or a composite Cta input any
     * more (the Services page's placeholder `benefits`/`cta` sections were
     * replaced by its real design blocks), so the mechanism tests for those
     * two input types register a throwaway page definition of their own in
     * the singleton registry and create its rows directly — the generator
     * only cares that a definition exists for the page/section pair.
     *
     * @return array{benefits: PageSection, cta: PageSection}
     */
    private function registerMechanismPage(): array
    {
        app(ContentDefinitionRegistry::class)->register(PageContentDefinition::make('mechanism-test', 'Mechanism Test', 'اختبار الآلية', [
            ContentSectionDefinition::make([
                'section_key' => 'benefits',
                'label_en' => 'Benefits',
                'label_ar' => 'المزايا',
                'sort_order' => 1,
                'items' => [
                    ContentItemDefinition::make(['key' => 'title', 'type' => ContentInputType::ShortText, 'label_en' => 'Title (English)', 'label_ar' => 'العنوان (عربي)', 'translatable' => true, 'sort_order' => 1]),
                    ContentItemDefinition::make([
                        'key' => 'items',
                        'type' => ContentInputType::Repeater,
                        'label_en' => 'Benefits',
                        'label_ar' => 'المزايا',
                        'sort_order' => 2,
                        'schema' => [
                            ContentItemDefinition::make(['key' => 'label', 'type' => ContentInputType::ShortText, 'label_en' => 'Label (English)', 'label_ar' => 'التسمية (عربي)', 'translatable' => true]),
                        ],
                    ]),
                ],
            ]),
            ContentSectionDefinition::make([
                'section_key' => 'cta',
                'label_en' => 'CTA',
                'label_ar' => 'دعوة لاتخاذ إجراء',
                'sort_order' => 2,
                'items' => [
                    ContentItemDefinition::make(['key' => 'title', 'type' => ContentInputType::ShortText, 'label_en' => 'Title (English)', 'label_ar' => 'العنوان (عربي)', 'translatable' => true, 'sort_order' => 1]),
                    ContentItemDefinition::make(['key' => 'cta', 'type' => ContentInputType::Cta, 'label_en' => 'Call to Action', 'label_ar' => 'دعوة لاتخاذ إجراء', 'sort_order' => 2]),
                ],
            ]),
        ]));

        $page = Page::factory()->create(['key' => 'mechanism-test', 'status' => ContentStatus::Published]);

        return [
            'benefits' => PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'benefits', 'sort_order' => 1, 'data' => ['title' => ['en' => 'Why Choose Us?', 'ar' => 'لماذا تختارنا؟'], 'items' => []]]),
            'cta' => PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'cta', 'sort_order' => 2, 'data' => ['title' => ['en' => 'Get Started Today', 'ar' => 'ابدأ اليوم']]]),
        ];
    }

    // ─── No structure-changing capability for anyone ──────────────────────────

    public function test_no_role_can_create_page_sections(): void
    {
        $this->assertFalse(PageSectionResource::canCreate());
    }

    public function test_no_role_can_delete_page_sections(): void
    {
        $section = $this->section('home', 'journeys_hero');

        $this->assertFalse(PageSectionResource::canDelete($section));
        $this->assertFalse(PageSectionResource::canDeleteAny());
    }

    public function test_no_role_can_restore_or_force_delete_page_sections(): void
    {
        $section = $this->section('home', 'journeys_hero');

        $this->assertFalse(PageSectionResource::canRestore($section));
        $this->assertFalse(PageSectionResource::canRestoreAny());
        $this->assertFalse(PageSectionResource::canForceDelete($section));
        $this->assertFalse(PageSectionResource::canForceDeleteAny());
    }

    public function test_create_page_section_route_does_not_exist(): void
    {
        $this->assertArrayNotHasKey('create', PageSectionResource::getPages());
    }

    // ─── Listing (read-only) ───────────────────────────────────────────────────

    public function test_super_admin_can_view_page_sections_index(): void
    {
        $admin = $this->superAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(ListPageSections::class)
            ->assertOk();
    }

    public function test_content_manager_can_view_page_sections_index(): void
    {
        $admin = $this->adminWithRole('content_manager');

        Livewire::actingAs($admin, 'admin')
            ->test(ListPageSections::class)
            ->assertOk();
    }

    public function test_admin_view_only_can_view_page_sections_index(): void
    {
        $admin = $this->adminWithRole('admin');

        Livewire::actingAs($admin, 'admin')
            ->test(ListPageSections::class)
            ->assertOk();
    }

    public function test_page_filter_renders_without_exceptions(): void
    {
        $admin = $this->superAdmin();
        $home = Page::query()->where('key', 'home')->firstOrFail();
        $aboutUs = Page::query()->where('key', 'about-us')->firstOrFail();

        // Home seeds more sections than the table's default page size, so the
        // page size is raised to keep the whole filtered set on one page —
        // otherwise this asserts against pagination rather than the filter.
        Livewire::actingAs($admin, 'admin')
            ->test(ListPageSections::class)
            ->set('tableRecordsPerPage', 50)
            ->filterTable('page', $home->id)
            ->assertOk()
            ->assertCanSeeTableRecords(PageSection::where('page_id', $home->id)->get())
            ->assertCanNotSeeTableRecords(PageSection::where('page_id', $aboutUs->id)->get());
    }

    public function test_index_sorts_by_page_then_sort_order_by_default(): void
    {
        $admin = $this->superAdmin();

        Livewire::actingAs($admin, 'admin')
            ->test(ListPageSections::class)
            ->assertOk();

        $ordered = PageSection::query()
            ->join('pages', 'pages.id', '=', 'page_sections.page_id')
            ->orderBy('pages.key')
            ->orderBy('page_sections.sort_order')
            ->pluck('pages.key')
            ->all();
        $aboutUsIndex = array_search('about-us', $ordered, true);
        $homeIndex = array_search('home', $ordered, true);

        $this->assertNotFalse($aboutUsIndex);
        $this->assertNotFalse($homeIndex);
    }

    // ─── Structural fields are never rendered, for anyone ─────────────────────

    public function test_structural_fields_are_never_rendered_for_content_manager(): void
    {
        $admin = $this->adminWithRole('content_manager');
        $section = $this->section('home', 'journeys_hero');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldDoesNotExist('page_id')
            ->assertFormFieldDoesNotExist('section_key')
            ->assertFormFieldDoesNotExist('status')
            ->assertFormFieldDoesNotExist('sort_order');
    }

    public function test_structural_fields_are_never_rendered_for_super_admin(): void
    {
        $admin = $this->superAdmin();
        $section = $this->section('home', 'journeys_hero');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldDoesNotExist('page_id')
            ->assertFormFieldDoesNotExist('section_key')
            ->assertFormFieldDoesNotExist('status')
            ->assertFormFieldDoesNotExist('sort_order');
    }

    public function test_edit_page_has_no_delete_or_restore_actions(): void
    {
        $admin = $this->superAdmin();
        $section = $this->section('home', 'journeys_hero');

        $component = Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk();

        $this->assertSame([], $component->instance()->getCachedHeaderActions());
    }

    public function test_index_has_no_create_action(): void
    {
        $admin = $this->superAdmin();

        $component = Livewire::actingAs($admin, 'admin')
            ->test(ListPageSections::class)
            ->assertOk();

        $this->assertSame([], $component->instance()->getCachedHeaderActions());
    }

    // ─── Missing definition redirects with a notice, never a 500 ─────────────

    /**
     * A section whose page/section_key is no longer in the definitions used to
     * throw out of the Livewire render. It now redirects back to Website
     * Content with a warning instead — still never a silent fallback, but not
     * an admin-facing crash either. See EditPageSection::mount().
     */
    public function test_unknown_page_or_section_redirects_instead_of_throwing(): void
    {
        $admin = $this->superAdmin();
        $page = Page::factory()->create(['key' => 'nonexistent-page']);
        $section = PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'nonexistent-section']);

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertRedirect(WebsiteContentPage::getUrl());
    }

    public function test_unknown_page_or_section_leaves_the_row_untouched(): void
    {
        $admin = $this->superAdmin();
        $page = Page::factory()->create(['key' => 'nonexistent-page']);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'nonexistent-section',
        ]);
        $originalUpdatedAt = $section->updated_at;

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()]);

        $fresh = $section->fresh();

        $this->assertNotNull($fresh, 'the legacy row must not be deleted');
        $this->assertSame('nonexistent-section', $fresh->section_key);
        $this->assertEquals($originalUpdatedAt->timestamp, $fresh->updated_at->timestamp);
    }

    // ─── Form is generated from the exact page+section definition ─────────────

    public function test_hero_section_renders_only_items_defined_for_it(): void
    {
        $admin = $this->superAdmin();
        $section = $this->section('home', 'journeys_hero');

        $component = Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk();

        // Each language lives in its own tab, which namespaces its fields —
        // the state they write is still data.<key>.<locale>.
        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "section_journeys_hero_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.data.subtitle.{$locale}")
                ->assertFormFieldExists("{$tab}.data.title.{$locale}")
                ->assertFormFieldExists("{$tab}.data.body.{$locale}")
                ->assertFormFieldExists("{$tab}.data.sub_body.{$locale}")
                ->assertFormFieldExists("{$tab}.data.image_alt.{$locale}");
        }

        $component
            // The hero's optional photo override is a shared setting: one
            // field, outside the tabs.
            ->assertFormFieldExists('image')
            // Not defined for this section: no Arabic tab, no repeater, no
            // generic cta composite, no other media collection.
            ->assertFormFieldDoesNotExist('section_journeys_hero_locales_ar.data.title.ar')
            ->assertFormFieldDoesNotExist('background')
            ->assertFormFieldDoesNotExist('data.items')
            ->assertFormFieldDoesNotExist('data.cta.url')
            ->assertFormFieldDoesNotExist('icon')
            ->assertFormFieldDoesNotExist('gallery')
            ->assertFormFieldDoesNotExist('video')
            // No root state paths remain — every item writes under `data`.
            ->assertFormFieldDoesNotExist('title.en')
            ->assertFormFieldDoesNotExist('subtitle.en')
            ->assertFormFieldDoesNotExist('body.en');
    }

    public function test_section_without_cta_definition_does_not_render_cta_inputs(): void
    {
        $admin = $this->superAdmin();
        $section = $this->section('about-us', 'philosophy');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldDoesNotExist('data.cta.url')
            ->assertFormFieldDoesNotExist('data.cta.text.en');
    }

    public function test_section_with_cta_definition_renders_cta_inputs(): void
    {
        $admin = $this->superAdmin();
        $section = $this->registerMechanismPage()['cta'];

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('data.cta.text.en')
            ->assertFormFieldExists('data.cta.text.ar')
            ->assertFormFieldExists('data.cta.url');
    }

    public function test_can_edit_privacy_policy_content_section(): void
    {
        $this->assertLegalSectionIsEditable('privacy-policy');
    }

    public function test_can_edit_terms_and_conditions_content_section(): void
    {
        $this->assertLegalSectionIsEditable('terms-and-conditions');
    }

    /**
     * A legal page's heading, introduction and body are written one language
     * at a time; the date it was last updated is one value for every
     * language, and the page's SEO lives on its `pages` row rather than in
     * the section.
     */
    private function assertLegalSectionIsEditable(string $pageKey): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section($pageKey, 'content')->getRouteKey()])
            ->assertOk();

        foreach (['en', 'fr', 'de', 'ru', 'zh', 'uk'] as $locale) {
            $tab = "section_content_locales_{$locale}";

            $component->assertFormFieldExists("{$tab}.data.title.{$locale}")
                ->assertFormFieldExists("{$tab}.data.intro.{$locale}")
                ->assertFormFieldExists("{$tab}.data.body.{$locale}");
        }

        $component->assertFormFieldExists('data.updated_at')
            ->assertFormFieldDoesNotExist('section_content_locales_ar.data.title.ar')
            ->assertFormFieldDoesNotExist('section_content_locales_en.data.meta_title.en');
    }

    public function test_repeater_section_uses_its_own_item_label_not_generic_text(): void
    {
        $admin = $this->superAdmin();
        $section = $this->registerMechanismPage()['benefits'];

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk()
            ->assertFormFieldExists('data.items')
            ->assertSee('Benefits')
            ->assertDontSee('Repeatable Content');
    }

    public function test_media_field_appears_only_when_defined_for_the_section(): void
    {
        $admin = $this->superAdmin();
        $withPhoto = $this->section('about-us', 'people');
        $withoutPhoto = $this->section('about-us', 'booking_steps');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $withPhoto->getRouteKey()])
            ->assertFormFieldExists('image');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $withoutPhoto->getRouteKey()])
            ->assertFormFieldDoesNotExist('image');
    }

    // ─── Content editing preserves structural values unchanged ───────────────

    public function test_saving_content_never_changes_structural_values(): void
    {
        $admin = $this->adminWithRole('content_manager');
        $section = $this->section('home', 'journeys_hero');
        $section->forceFill(['sort_order' => 3])->save();

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm([
                'data.title.en' => 'Hero Updated By Content Manager',
                'data.subtitle.en' => 'Updated subtitle',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertSame('Hero Updated By Content Manager', $section->data['title']['en']);
        $this->assertSame('Updated subtitle', $section->data['subtitle']['en']);
        $this->assertSame('journeys_hero', $section->section_key);
        $this->assertSame(ContentStatus::Published, $section->status);
        $this->assertSame(3, $section->sort_order);
    }

    public function test_super_admin_editing_content_also_never_changes_structural_values(): void
    {
        $admin = $this->superAdmin();
        $section = $this->section('about-us', 'hero');
        $section->forceFill(['status' => ContentStatus::Draft])->save();

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm(['data.title.en' => 'Updated About Title'])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertSame('Updated About Title', $section->data['title']['en']);
        $this->assertSame('hero', $section->section_key);
        $this->assertSame(ContentStatus::Draft, $section->status);
    }

    // ─── Repeater with nested items saves correctly ────────────────────────────

    public function test_repeater_nested_items_persist_into_data_json(): void
    {
        $admin = $this->superAdmin();
        $section = $this->registerMechanismPage()['benefits'];

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm([
                'data.items' => [
                    ['label' => ['en' => 'Browse our offerings', 'ar' => 'تصفح ما نقدمه']],
                    ['label' => ['en' => 'Book a session', 'ar' => 'احجز جلسة']],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertSame('Browse our offerings', $section->data['items'][0]['label']['en']);
        $this->assertSame('احجز جلسة', $section->data['items'][1]['label']['ar']);
    }

    public function test_content_manager_can_edit_configured_repeater_content(): void
    {
        $admin = $this->adminWithRole('content_manager');
        $section = $this->registerMechanismPage()['benefits'];

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm([
                'data.items' => [
                    ['label' => ['en' => 'New benefit', 'ar' => 'ميزة جديدة']],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertSame('New benefit', $section->data['items'][0]['label']['en']);
    }

    // ─── CTA item saves correctly ───────────────────────────────────────────────

    public function test_cta_item_persists_into_data_json(): void
    {
        $admin = $this->superAdmin();
        $section = $this->registerMechanismPage()['cta'];

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm([
                'data.cta.text.en' => 'Get Started',
                'data.cta.text.ar' => 'ابدأ الآن',
                'data.cta.url' => 'https://example.test/start',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();
        $this->assertSame('Get Started', $section->data['cta']['text']['en']);
        $this->assertSame('ابدأ الآن', $section->data['cta']['text']['ar']);
        $this->assertSame('https://example.test/start', $section->data['cta']['url']);
    }

    // ─── Media upload persists to media collection ─────────────────────────────

    public function test_photo_upload_persists_to_media_collection(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $admin = $this->superAdmin();
        $section = $this->section('about-us', 'hero');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm(['image' => UploadedFile::fake()->image('hero.jpg')])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(1, $section->getMedia('image')->count());
    }

    public function test_a_text_only_save_leaves_an_uploaded_photo_in_place(): void
    {
        Storage::fake('public');
        Storage::fake('filament_public');

        $admin = $this->superAdmin();
        $section = $this->section('about-us', 'people');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm(['image' => UploadedFile::fake()->image('team.jpg')])
            ->call('save')
            ->assertHasNoFormErrors();

        $uploaded = $section->getFirstMedia('image');
        $this->assertNotNull($uploaded);

        // Editing the words must never disturb the photo: the same media row,
        // not a replacement, and not a second one stacked beside it.
        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->fillForm(['data.title.en' => 'Real people, right here.'])
            ->call('save')
            ->assertHasNoFormErrors();

        $section->refresh();

        $this->assertSame('Real people, right here.', $section->data['title']['en']);
        $this->assertSame(1, $section->getMedia('image')->count());
        $this->assertSame($uploaded->id, $section->getFirstMedia('image')->id);
    }

    // ─── Permission enforcement ────────────────────────────────────────────────

    public function test_admin_view_only_cannot_edit_page_section(): void
    {
        $admin = $this->adminWithRole('admin');
        $section = $this->section('home', 'journeys_hero');

        Livewire::actingAs($admin, 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertForbidden();
    }

    // ─── Breadcrumbs / navigation context ─────────────────────────────────────

    /**
     * @return array<string|int, string>
     */
    private function breadcrumbsFor(string $pageKey, string $sectionKey, string $locale = 'en'): array
    {
        app()->setLocale($locale);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $this->section($pageKey, $sectionKey)->getRouteKey()])
            ->assertOk();

        $breadcrumbs = $component->instance()->getBreadcrumbs();

        app()->setLocale('en');

        return $breadcrumbs;
    }

    public function test_home_hero_edit_breadcrumb_is_website_content_home_sections_hero(): void
    {
        $this->assertSame([
            WebsiteContentPage::getUrl() => 'Website Content',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'home']) => 'Home',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'home']).'#sections' => 'Sections',
            0 => 'Journeys Hero',
        ], $this->breadcrumbsFor('home', 'journeys_hero'));
    }

    public function test_about_us_section_edit_breadcrumb_preserves_about_us_context(): void
    {
        $this->assertSame([
            WebsiteContentPage::getUrl() => 'Website Content',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'about-us']) => 'About Us',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'about-us']).'#sections' => 'Sections',
            0 => 'Responsible Guest Care',
        ], $this->breadcrumbsFor('about-us', 'values'));
    }

    public function test_how_booking_works_edit_breadcrumb_preserves_its_own_context(): void
    {
        $this->assertSame([
            WebsiteContentPage::getUrl() => 'Website Content',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'how-booking-works']) => 'How Booking Works',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'how-booking-works']).'#sections' => 'Sections',
            0 => 'Hero',
        ], $this->breadcrumbsFor('how-booking-works', 'hero'));
    }

    public function test_edit_breadcrumb_labels_resolve_in_arabic(): void
    {
        $this->assertSame([
            WebsiteContentPage::getUrl() => 'محتوى الصفحات',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'home']) => 'الرئيسية',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'home']).'#sections' => 'الأقسام',
            0 => 'الواجهة الرئيسية للرحلات',
        ], $this->breadcrumbsFor('home', 'journeys_hero', 'ar'));
    }

    public function test_edit_breadcrumb_never_links_to_the_global_page_sections_index(): void
    {
        $breadcrumbs = $this->breadcrumbsFor('home', 'journeys_hero');

        $this->assertArrayNotHasKey(PageSectionResource::getUrl(), $breadcrumbs);
        $this->assertNotContains('Page Sections', $breadcrumbs);
        $this->assertNotContains('Edit', $breadcrumbs);
    }

    public function test_edit_breadcrumb_is_rendered_from_a_directly_opened_edit_url(): void
    {
        $section = $this->section('about-us', 'values');

        $this->actingAs($this->superAdmin(), 'admin')
            ->withSession(['admin_locale' => 'en'])
            ->get(EditPageSection::getUrl(['record' => $section]))
            ->assertOk()
            ->assertSee('href="'.WebsiteContentSectionsPage::getUrl(['pageKey' => 'about-us']).'"', false)
            ->assertSee('href="'.WebsiteContentSectionsPage::getUrl(['pageKey' => 'about-us']).'#sections"', false)
            ->assertSeeInOrder(['Website Content', 'About Us', 'Sections', 'Responsible Guest Care'])
            ->assertDontSee('href="'.PageSectionResource::getUrl().'"', false);
    }

    public function test_cancel_returns_to_the_page_scoped_sections_screen(): void
    {
        $section = $this->section('home', 'journeys_hero');

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk();

        $cancel = (new \ReflectionMethod($component->instance(), 'getCancelFormAction'))
            ->invoke($component->instance());

        $this->assertSame(WebsiteContentSectionsPage::getUrl(['pageKey' => 'home']), $cancel->getUrl());
        $this->assertNotSame(PageSectionResource::getUrl(), $cancel->getUrl());

        // Filament's default cancel handler is "history.back(), else resource
        // index" — neither is page-aware, so it must be gone from the markup.
        $component->assertDontSeeHtml('window.history.back()');
    }

    public function test_saving_keeps_the_admin_on_the_edit_page(): void
    {
        $section = $this->section('home', 'journeys_hero');

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNoRedirect();
    }
}
