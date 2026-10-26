<?php

namespace Tests\Feature\Cms;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContentStatus;
use App\Filament\Pages\RobotsSettingsPage;
use App\Filament\Pages\WebsiteContentPage;
use App\Filament\Pages\WebsiteContentPageSettingsPage;
use App\Filament\Pages\WebsiteContentSectionsPage;
use App\Filament\Resources\PageSectionResource;
use App\Filament\Resources\PageSectionResource\Pages\EditPageSection;
use App\Models\Admin;
use App\Models\Page;
use App\Models\PageSection;
use App\Support\Content\Definitions\ContentDefinitionRegistry;
use Database\Seeders\RolesPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class WebsiteContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesPermissionsSeeder::class);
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

    // ─── WebsiteContentPage ──────────────────────────────────────────────────

    public function test_super_admin_can_access_website_content_page(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class)
            ->assertOk();
    }

    public function test_content_manager_can_access_website_content_page(): void
    {
        Livewire::actingAs($this->adminWithRole('content_manager'), 'admin')
            ->test(WebsiteContentPage::class)
            ->assertOk();
    }

    public function test_admin_view_only_can_access_website_content_page(): void
    {
        Livewire::actingAs($this->adminWithRole('admin'), 'admin')
            ->test(WebsiteContentPage::class)
            ->assertOk();
    }

    /**
     * One card per defined content page, plus the crawler files (robots.txt
     * / sitemap). The page count is asserted against the registry rather
     * than a literal, because the registry is the inventory — there is no
     * second list to drift from it. The header and footer are one of those
     * pages, so there is no separate footer card.
     */
    public function test_website_content_page_shows_a_card_per_defined_page_plus_the_global_cards(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class);

        $definedPages = count(app(ContentDefinitionRegistry::class)->allPages());

        $this->assertCount($definedPages + 1, $component->instance()->getCards());
    }

    public function test_card_keys_are_exactly_the_defined_pages_plus_the_global_cards(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class);

        $definedKeys = array_map(
            fn ($definition): string => $definition->key,
            app(ContentDefinitionRegistry::class)->allPages(),
        );

        $this->assertSame(
            [...$definedKeys, 'crawler-files'],
            collect($component->instance()->getCards())->pluck('key')->all(),
        );
    }

    public function test_every_page_card_links_to_its_own_seo_settings_screen(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class);

        $cards = collect($component->instance()->getCards())->keyBy('key');

        $this->assertSame(
            WebsiteContentPageSettingsPage::getUrl(['pageKey' => 'home']),
            $cards['home']['seoUrl'],
        );

        // The crawler files are not a page, and the header and footer are
        // drawn around every page rather than being one — neither has a
        // public address, so neither has a per-page SEO screen.
        $this->assertNull($cards['crawler-files']['seoUrl']);
        $this->assertNull($cards['shared']['seoUrl']);
    }

    public function test_crawler_files_card_links_to_the_robots_settings_page(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class);

        $cards = collect($component->instance()->getCards())->keyBy('key');

        $this->assertSame(RobotsSettingsPage::getUrl(), $cards['crawler-files']['url']);
    }

    public function test_website_content_page_has_no_create_or_add_page_button(): void
    {
        // PageResource was deleted in Phase 3I — there is no generic "create
        // page" URL left to link to anywhere in the admin.
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class)
            ->assertDontSeeHtml('/admin/pages/create');
    }

    public function test_no_website_content_card_links_to_page_resource(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class);

        $urls = collect($component->instance()->getCards())->pluck('url')->filter();

        foreach ($urls as $url) {
            $this->assertStringNotContainsString('/admin/pages', (string) $url);
        }
    }

    public function test_privacy_and_terms_cards_resolve_to_sections_page_urls(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class);

        $cards = collect($component->instance()->getCards())->keyBy('key');

        $this->assertSame(WebsiteContentSectionsPage::getUrl(['pageKey' => 'privacy-policy']), $cards['privacy-policy']['url']);
        $this->assertSame(WebsiteContentSectionsPage::getUrl(['pageKey' => 'terms-and-conditions']), $cards['terms-and-conditions']['url']);
        $this->assertFalse($cards['privacy-policy']['disabled']);
        $this->assertFalse($cards['terms-and-conditions']['disabled']);
    }

    public function test_the_header_and_footer_card_opens_their_own_sections(): void
    {
        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentPage::class);

        $cards = collect($component->instance()->getCards())->keyBy('key');

        // The chrome is a page of sections like any other; only the logos and
        // the addresses it displays live in Settings.
        $this->assertSame(
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'shared']),
            $cards['shared']['url'],
        );
        $this->assertSame(__('admin.cms.website_content_type_global'), $cards['shared']['type']);
    }

    // ─── WebsiteContentSectionsPage ──────────────────────────────────────────

    public function test_sections_page_loads_for_all_known_page_keys(): void
    {
        $admin = $this->superAdmin();

        foreach (['home', 'about-us', 'privacy-policy', 'terms-and-conditions'] as $pageKey) {
            Livewire::actingAs($admin, 'admin')
                ->test(WebsiteContentSectionsPage::class, ['pageKey' => $pageKey])
                ->assertOk();
        }
    }

    public function test_unknown_page_key_returns_404(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'does-not-exist'])
            ->assertNotFound();
    }

    public function test_sections_are_listed_in_sort_order(): void
    {
        // The list is definition-filtered, so these must be real home
        // section keys — the ordering itself is what is under test.
        $page = Page::factory()->create(['key' => 'home']);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'featured_journeys', 'sort_order' => 2]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero', 'sort_order' => 1]);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'transfer_banner', 'sort_order' => 3]);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'home']);

        $keys = $component->instance()->getSections()->pluck('section_key')->all();

        $this->assertSame(['journeys_hero', 'featured_journeys', 'transfer_banner'], $keys);
    }

    public function test_sections_page_shows_draft_sections_too(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'journeys_hero',
            'status' => ContentStatus::Draft,
        ]);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'home']);

        $keys = $component->instance()->getSections()->pluck('section_key')->all();

        $this->assertContains('journeys_hero', $keys);
    }

    public function test_sections_page_has_no_create_section_button(): void
    {
        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'home'])
            ->assertOk();

        $this->assertArrayNotHasKey('create', PageSectionResource::getPages());
    }

    public function test_section_edit_links_point_to_correct_page_section_resource_edit_urls(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        $section = PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'hero']);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'home']);

        $this->assertSame(
            EditPageSection::getUrl(['record' => $section]),
            $component->instance()->getEditUrl($section)
        );
    }

    // ─── Sections page breadcrumbs / page scoping ────────────────────────────

    public function test_sections_page_breadcrumb_is_website_content_page_sections(): void
    {
        Page::factory()->create(['key' => 'about-us']);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'about-us'])
            ->assertOk();

        $this->assertSame([
            WebsiteContentPage::getUrl() => 'Website Content',
            WebsiteContentSectionsPage::getUrl(['pageKey' => 'about-us']) => 'About Us',
            0 => 'Sections',
        ], $component->instance()->getBreadcrumbs());
    }

    public function test_sections_page_breadcrumb_resolves_in_arabic(): void
    {
        Page::factory()->create(['key' => 'home']);
        app()->setLocale('ar');

        try {
            $component = Livewire::actingAs($this->superAdmin(), 'admin')
                ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'home'])
                ->assertOk();

            $this->assertSame([
                WebsiteContentPage::getUrl() => 'محتوى الصفحات',
                WebsiteContentSectionsPage::getUrl(['pageKey' => 'home']) => 'الرئيسية',
                0 => 'الأقسام',
            ], $component->instance()->getBreadcrumbs());
        } finally {
            app()->setLocale('en');
        }
    }

    public function test_sections_url_is_page_scoped_and_never_the_global_index(): void
    {
        $sectionsUrl = WebsiteContentSectionsPage::sectionsUrl('home');

        $this->assertSame(WebsiteContentSectionsPage::getUrl(['pageKey' => 'home']).'#sections', $sectionsUrl);
        $this->assertStringNotContainsString(PageSectionResource::getUrl(), $sectionsUrl);
    }

    public function test_sections_page_lists_only_the_sections_of_its_own_page(): void
    {
        $home = Page::factory()->create(['key' => 'home']);
        $aboutUs = Page::factory()->create(['key' => 'about-us']);
        $howBookingWorks = Page::factory()->create(['key' => 'how-booking-works']);

        PageSection::factory()->create(['page_id' => $home->id, 'section_key' => 'journeys_hero', 'sort_order' => 1]);
        PageSection::factory()->create(['page_id' => $aboutUs->id, 'section_key' => 'values', 'sort_order' => 1]);
        PageSection::factory()->create(['page_id' => $aboutUs->id, 'section_key' => 'hero', 'sort_order' => 2]);
        PageSection::factory()->create(['page_id' => $howBookingWorks->id, 'section_key' => 'hero', 'sort_order' => 1]);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'about-us']);

        $sections = $component->instance()->getSections();

        $this->assertCount(2, $sections);
        $this->assertSame([$aboutUs->id], $sections->pluck('page_id')->unique()->values()->all());
    }

    // ─── Navigation visibility ───────────────────────────────────────────────

    public function test_content_manager_does_not_see_page_section_resource_in_sidebar(): void
    {
        $this->actingAs($this->adminWithRole('content_manager'), 'admin');

        $this->assertFalse(PageSectionResource::shouldRegisterNavigation());
    }

    public function test_super_admin_does_not_see_page_section_resource_in_sidebar(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $this->assertFalse(PageSectionResource::shouldRegisterNavigation());
    }

    public function test_website_content_page_is_still_registered_in_navigation(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $this->assertTrue(WebsiteContentPage::shouldRegisterNavigation());
    }

    // ─── Create/delete gating ────────────────────────────────────────────────

    public function test_no_one_can_create_page_sections_including_super_admin(): void
    {
        $this->assertFalse(PageSectionResource::canCreate());
    }

    public function test_content_manager_can_still_edit_existing_page_section(): void
    {
        // PageSectionResource's form is definition-driven — use a real,
        // definition-backed page key/section_key rather than random factory data.
        $page = Page::factory()->create(['key' => 'home']);
        $section = PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero']);

        Livewire::actingAs($this->adminWithRole('content_manager'), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertOk();
    }

    // ─── Legacy (no longer defined) sections ─────────────────────────────────

    /**
     * A page_sections row whose section_key was dropped from the definitions
     * has no form to build. It must not 500, and — crucially — the row must
     * survive untouched; it is only hidden from the editor.
     */
    public function test_legacy_section_edit_redirects_instead_of_crashing(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'removed_legacy_section',
        ]);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()])
            ->assertRedirect(WebsiteContentPage::getUrl());
    }

    public function test_legacy_section_row_is_neither_deleted_nor_rewritten_by_the_edit_attempt(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        $section = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'removed_legacy_section',
            'data' => ['title' => 'Legacy title'],
        ]);
        $originalUpdatedAt = $section->updated_at;

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(EditPageSection::class, ['record' => $section->getRouteKey()]);

        $this->assertDatabaseHas('page_sections', [
            'id' => $section->id,
            'section_key' => 'removed_legacy_section',
        ]);

        $fresh = $section->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(['title' => 'Legacy title'], $fresh->data);
        $this->assertEquals($originalUpdatedAt->timestamp, $fresh->updated_at->timestamp);
    }

    public function test_legacy_section_is_excluded_from_the_admin_sections_list(): void
    {
        $page = Page::factory()->create(['key' => 'home']);
        PageSection::factory()->create(['page_id' => $page->id, 'section_key' => 'journeys_hero', 'sort_order' => 1]);
        $legacy = PageSection::factory()->create([
            'page_id' => $page->id,
            'section_key' => 'removed_legacy_section',
            'sort_order' => 2,
        ]);

        $component = Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(WebsiteContentSectionsPage::class, ['pageKey' => 'home']);

        $keys = $component->instance()->getSections()->pluck('section_key')->all();

        $this->assertContains('journeys_hero', $keys);
        $this->assertNotContains('removed_legacy_section', $keys);

        // Hidden from the editor, but still stored.
        $this->assertDatabaseHas('page_sections', ['id' => $legacy->id]);
    }
}
