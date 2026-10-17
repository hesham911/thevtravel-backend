<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\SettingsPage;
use App\Filament\Pages\WebsiteContentPageSettingsPage;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Filament\Resources\ProjectResource\Pages\EditProject;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Http\Requests\Api\Public\Landing\JobApplicationRequest;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Models\Project;
use App\Models\Service;
use App\Models\Setting;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use App\Support\Content\Definitions\ContentItemDefinition;
use App\Support\Content\Definitions\ContentSectionDefinition;
use App\Support\Content\Definitions\PageContentDefinition;
use App\Support\Content\Enums\ContentInputType;
use App\Support\Content\Validation\ContentInputValidationMapper;
use Database\Seeders\HomeSeeder;
use Database\Seeders\PageSectionSeeder;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * CMS/content link inputs are frontend navigation targets, so they accept a
 * relative route, an anchor, a mailto:/tel: or an absolute URL alike and
 * store the value exactly as entered — none of them carry Laravel's `url`
 * rule (which only admits absolute http(s) URLs). Length limits stay.
 *
 * System URLs that genuinely must be absolute keep their strict rule: a
 * page's SEO canonical URL and an applicant's LinkedIn profile URL.
 */
class LinkInputValidationTest extends TestCase
{
    use RefreshDatabase;

    private const LINK_EXAMPLES = [
        '/services',
        '/contact-us',
        '#contact',
        'mailto:info@example.com',
        'tel:+201234567890',
        'https://example.com',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('filament_public');
        $this->seed(RolesPermissionsSeeder::class);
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

    // ─── Shared validation source (ContentInputValidationMapper / AdminInputs::url) ──

    public function test_content_url_rules_accept_every_navigation_target_and_still_bound_the_length(): void
    {
        $rules = (new ContentInputValidationMapper)->rulesFor(ContentInputType::Url);

        $this->assertNotContains('url', $rules);
        $this->assertNotContains('active_url', $rules);

        foreach (self::LINK_EXAMPLES as $link) {
            $this->assertTrue(Validator::make(['link' => $link], ['link' => $rules])->passes(), "{$link} must be accepted.");
        }

        $this->assertTrue(Validator::make(['link' => str_repeat('a', 2048)], ['link' => $rules])->passes());
        $this->assertFalse(Validator::make(['link' => str_repeat('a', 2049)], ['link' => $rules])->passes(), 'max:2048 still applies.');
    }

    /** The CTA composite's URL input is built by AdminInputs::url() — the shared helper. */
    public function test_a_section_cta_url_accepts_relative_and_anchor_links_and_stores_them_verbatim(): void
    {
        app(ContentDefinitionRegistry::class)->register(PageContentDefinition::make('link-test', 'Link Test', 'اختبار الروابط', [
            ContentSectionDefinition::make([
                'section_key' => 'cta',
                'label_en' => 'CTA',
                'label_ar' => 'دعوة',
                'sort_order' => 1,
                'items' => [
                    ContentItemDefinition::make(['key' => 'cta', 'type' => ContentInputType::Cta, 'label_en' => 'Call to Action', 'label_ar' => 'دعوة', 'sort_order' => 1]),
                ],
            ]),
        ]));
        $page = Page::factory()->create(['key' => 'link-test', 'status' => ContentStatus::Published]);
        $section = PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'cta', 'data' => []]);

        foreach (['/contact-us', '#pricing', 'tel:+201234567890'] as $link) {
            Livewire::actingAs($this->superAdmin(), 'admin')
                ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
                ->fillForm(['data.cta.text.en' => 'Go', 'data.cta.text.ar' => 'اذهب', 'data.cta.url' => $link])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($link, $section->fresh()->data['cta']['url']);
        }
    }

    // ─── SectionItemsRepeater `link` ─────────────────────────────────────────

    /**
     * The seeded Technology Banner slide links to the frontend route
     * "/services/technology-solutions"; with the old `url` rule the row could
     * not be saved at all without rewriting that link.
     */
    public function test_the_seeded_technology_banner_slide_saves_with_its_relative_link_untouched(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $section = PageSection::query()->where('section_key', 'technology_banner')->firstOrFail();
        $slide = $section->items()->ordered()->firstOrFail();
        $this->assertSame('/services/technology-solutions', $slide->link);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()]);

        $items = $component->get('data.items');
        $items["record-{$slide->id}"]['title']['en'] = 'Technology Solutions (edited)';

        $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

        $slide->refresh();
        $this->assertSame('/services/technology-solutions', $slide->link);
        $this->assertSame('Technology Solutions (edited)', $slide->getTranslation('title', 'en'));
    }

    public function test_a_section_item_link_accepts_every_navigation_target_and_keeps_its_length_limit(): void
    {
        $this->seed(PageSectionSeeder::class);
        $this->seed(HomeSeeder::class);

        $section = PageSection::query()->where('section_key', 'partners')->firstOrFail();
        $partner = $section->items()->ordered()->firstOrFail();
        $admin = $this->superAdmin();

        foreach (self::LINK_EXAMPLES as $link) {
            $component = Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->getRouteKey()]);
            $items = $component->get('data.items');
            $items["record-{$partner->id}"]['link'] = $link;

            $component->set('data.items', $items)->call('save')->assertHasNoFormErrors();

            $this->assertSame($link, $partner->fresh()->link, "{$link} must be stored exactly as entered.");
        }

        $component = Livewire::actingAs($admin, 'admin')->test(EditPageSection::class, ['record' => $section->getRouteKey()]);
        $items = $component->get('data.items');
        $items["record-{$partner->id}"]['link'] = '/'.str_repeat('a', 255);

        $component->set('data.items', $items)->call('save')->assertHasFormErrors(["items.record-{$partner->id}.link" => 'max']);
    }

    // ─── Resource link fields ────────────────────────────────────────────────

    public function test_service_cta_link_accepts_every_navigation_target(): void
    {
        $service = Service::factory()->create();
        $admin = $this->superAdmin();

        foreach (self::LINK_EXAMPLES as $link) {
            Livewire::actingAs($admin, 'admin')
                ->test(EditService::class, ['record' => $service->getRouteKey()])
                ->fillForm(['cta_link' => $link])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($link, $service->fresh()->cta_link);
        }

        Livewire::actingAs($admin, 'admin')
            ->test(EditService::class, ['record' => $service->getRouteKey()])
            ->fillForm(['cta_link' => '/'.str_repeat('a', 255)])
            ->call('save')
            ->assertHasFormErrors(['cta_link' => 'max']);
    }

    public function test_project_external_url_accepts_every_navigation_target(): void
    {
        $project = Project::factory()->create();
        $admin = $this->superAdmin();

        foreach (self::LINK_EXAMPLES as $link) {
            Livewire::actingAs($admin, 'admin')
                ->test(EditProject::class, ['record' => $project->getRouteKey()])
                ->fillForm(['external_url' => $link])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($link, $project->fresh()->external_url);
        }
    }

    public function test_social_link_settings_accept_tel_and_wa_me_style_links(): void
    {
        $whatsapp = Setting::factory()->create(['key' => 'social_whatsapp', 'group' => 'social', 'is_public' => true, 'value' => '']);
        $admin = $this->superAdmin();

        foreach (['tel:+201234567890', 'https://wa.me/201234567890', '/contact-us', 'mailto:info@example.com'] as $link) {
            Livewire::actingAs($admin, 'admin')
                ->test(SettingsPage::class)
                ->fillForm(["setting_{$whatsapp->id}" => $link])
                ->call('save')
                ->assertHasNoFormErrors();

            $this->assertSame($link, $whatsapp->fresh()->value);
        }
    }

    // ─── Still strict: system URLs that must be absolute ─────────────────────

    /** A <link rel="canonical"> must be an absolute URL to mean anything to a crawler. */
    public function test_a_page_canonical_url_still_requires_an_absolute_url(): void
    {
        $this->seed(PageSectionSeeder::class);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPageSettingsPage::class, ['pageKey' => 'about-us'])
            ->assertOk();

        $component->set('data.canonical_url', '/about-us')->call('save')->assertHasFormErrors(['canonical_url' => 'url']);
        $component->set('data.canonical_url', 'https://example.com/about-us')->call('save')->assertHasNoFormErrors();
    }

    /** An applicant's LinkedIn profile is an external address, not a site navigation link. */
    public function test_job_application_linkedin_url_still_requires_an_absolute_url(): void
    {
        $this->assertContains('url', (new JobApplicationRequest)->rules()['linkedin_url']);
    }
}
