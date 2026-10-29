<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Filament\Resources\BlogCategoryResource;
use App\Filament\Resources\BlogResource;
use App\Models\Admin;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Sidebar organisation of the admin panel: which group each resource/page
 * lands in, the order of groups and of items inside them, in both locales.
 * Purely presentational — authorization and routes are asserted unchanged.
 */
class AdminNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);
    }

    private function adminWithRole(string $roleName, AdminType $type = AdminType::Admin): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => $type,
            'password' => Hash::make('password'),
        ]);
        $admin->assignRole($roleName);

        return $admin;
    }

    /**
     * Render the sidebar as [group label => [item labels in order]], with the
     * ungrouped items keyed by ''. Mirrors what Filament hands to the sidebar
     * view, including visibility checks (canAccess / canViewAny).
     *
     * @return array<string, array<int, string>>
     */
    private function sidebar(Admin $admin, string $locale): array
    {
        App::setLocale($locale);
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return collect(Filament::getNavigation())
            ->mapWithKeys(fn (NavigationGroup $group): array => [
                (string) $group->getLabel() => collect($group->getItems())
                    ->map(fn (NavigationItem $item): string => $item->getLabel())
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    public function test_super_admin_sees_the_requested_grouping_in_english(): void
    {
        $sidebar = $this->sidebar($this->adminWithRole('super_admin', AdminType::SuperAdmin), 'en');

        $this->assertSame([
            '',
            'Content Management',
            'Transportation',
            'Support',
            'Marketing Settings',
            'Settings',
        ], array_keys($sidebar));

        $this->assertSame(['Dashboard'], $sidebar['']);
        $this->assertSame(
            ['Website Content', 'FAQs', 'FAQ Categories', 'Testimonials', 'Journeys', 'Destinations', 'Interests'],
            $sidebar['Content Management'],
        );
        $this->assertSame(['Transfer Bookings', 'Drivers'], $sidebar['Transportation']);
        $this->assertSame(['Messages'], $sidebar['Support']);
        $this->assertSame(
            ['Google Analytics Settings', 'Pixel Settings', 'Website Analytics', 'Newsletter Subscribers'],
            $sidebar['Marketing Settings'],
        );
        $this->assertSame(['Site Settings', 'Permissions'], $sidebar['Settings']);
    }

    public function test_super_admin_sees_the_requested_grouping_in_arabic(): void
    {
        $sidebar = $this->sidebar($this->adminWithRole('super_admin', AdminType::SuperAdmin), 'ar');

        $this->assertSame([
            '',
            'إدارة المحتوى',
            'النقل',
            'الدعم',
            'إعدادات التسويق',
            'الإعدادات',
        ], array_keys($sidebar));

        $this->assertSame(['لوحة التحكم'], $sidebar['']);
        $this->assertSame(
            ['محتوى الصفحات', 'الأسئلة الشائعة', 'تصنيفات الأسئلة', 'آراء العملاء', 'الرحلات', 'الوجهات', 'الاهتمامات'],
            $sidebar['إدارة المحتوى'],
        );
        $this->assertSame(['حجوزات النقل', 'السائقون'], $sidebar['النقل']);
        $this->assertSame(['مشتركو النشرة البريدية'], array_slice($sidebar['إعدادات التسويق'], -1));
        $this->assertSame(['إعدادات الموقع', 'الصلاحيات'], $sidebar['الإعدادات']);
    }

    public function test_website_content_is_not_a_standalone_item(): void
    {
        $sidebar = $this->sidebar($this->adminWithRole('super_admin', AdminType::SuperAdmin), 'en');

        $this->assertNotContains('Website Content', $sidebar['']);
        $this->assertContains('Website Content', $sidebar['Content Management']);
    }

    public function test_hidden_page_section_resources_stay_out_of_the_sidebar(): void
    {
        $sidebar = $this->sidebar($this->adminWithRole('super_admin', AdminType::SuperAdmin), 'en');

        $this->assertNotContains('Page Sections', $sidebar['Content Management']);
        $this->assertNotContains('Section Items', $sidebar['Content Management']);
    }

    public function test_blog_resources_stay_out_of_the_sidebar(): void
    {
        $sidebar = $this->sidebar($this->adminWithRole('super_admin', AdminType::SuperAdmin), 'en');

        foreach ($sidebar as $items) {
            $this->assertNotContains('Blog Posts', $items);
            $this->assertNotContains('Blog Categories', $items);
        }
    }

    public function test_hiding_blog_navigation_keeps_its_routes_reachable(): void
    {
        $admin = $this->adminWithRole('super_admin', AdminType::SuperAdmin);

        $this->actingAs($admin, 'admin')
            ->get(BlogResource::getUrl('index'))
            ->assertOk();

        $this->actingAs($admin, 'admin')
            ->get(BlogCategoryResource::getUrl('index'))
            ->assertOk();
    }

    public function test_grouping_does_not_change_permission_based_visibility(): void
    {
        // The seeded "admin" role has content.view + reports.view but no
        // settings/marketing/contact-message permissions: ContentPolicy-bound
        // resources remain visible in their new groups, everything else
        // remains hidden.
        $sidebar = $this->sidebar($this->adminWithRole('admin'), 'en');

        $this->assertArrayHasKey('Content Management', $sidebar);
        $this->assertArrayNotHasKey('Support', $sidebar);
        $this->assertSame(['Permissions'], $sidebar['Settings']);
        $this->assertSame(['Website Analytics', 'Newsletter Subscribers'], $sidebar['Marketing Settings']);
    }

    public function test_admin_without_content_permission_sees_none_of_the_content_groups(): void
    {
        $noContent = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $noContent->givePermissionTo('admins.view');

        $sidebar = $this->sidebar($noContent, 'en');

        $this->assertArrayNotHasKey('Content Management', $sidebar);
        $this->assertArrayNotHasKey('Marketing Settings', $sidebar);
        $this->assertSame(['Dashboard'], $sidebar['']);
    }

    public function test_dashboard_renders_the_grouped_sidebar_in_english(): void
    {
        $this->assertDashboardSidebarRendersGroups('en');
    }

    public function test_dashboard_renders_the_grouped_sidebar_in_arabic(): void
    {
        $this->assertDashboardSidebarRendersGroups('ar');
    }

    /**
     * One locale per test: Filament's NavigationManager is container-scoped
     * and mounts item labels once, so a second in-process request would
     * reuse the first locale's labels (a fresh request never does).
     */
    private function assertDashboardSidebarRendersGroups(string $locale): void
    {
        $response = $this
            ->actingAs($this->adminWithRole('super_admin', AdminType::SuperAdmin), 'admin')
            ->withSession(['admin_locale' => $locale])
            ->get(route('filament.admin.pages.dashboard'));

        $response->assertOk();

        preg_match_all('/fi-sidebar-group-label[^>]*>\s*([^<]+?)\s*</u', $response->getContent(), $matches);
        $renderedGroups = array_map(fn (string $label): string => html_entity_decode($label), $matches[1]);

        $this->assertSame([
            __('admin.cms.navigation_group_content_management', locale: $locale),
            __('admin.transportation.navigation_group', locale: $locale),
            __('admin.cms.navigation_group_support', locale: $locale),
            __('admin.cms.navigation_group_marketing', locale: $locale),
            __('admin.cms.navigation_group_settings', locale: $locale),
        ], $renderedGroups);

        $response->assertSee(__('admin.cms.website_content_navigation_label', locale: $locale));
    }

    public function test_grouping_does_not_change_resource_and_page_urls(): void
    {
        $this->sidebar($this->adminWithRole('super_admin', AdminType::SuperAdmin), 'en');

        $expected = [
            'filament.admin.pages.website-content' => '/website-content',
            'filament.admin.resources.blogs.index' => '/blogs',
            'filament.admin.resources.blog-categories.index' => '/blog-categories',
            'filament.admin.resources.faqs.index' => '/faqs',
            'filament.admin.resources.faq-categories.index' => '/faq-categories',
            'filament.admin.resources.testimonials.index' => '/testimonials',
            'filament.admin.resources.newsletter-subscribers.index' => '/newsletter-subscribers',
            'filament.admin.resources.contact-messages.index' => '/contact-messages',
            'filament.admin.pages.permissions' => '/permissions',
            'filament.admin.pages.settings' => '/settings',
        ];

        foreach ($expected as $routeName => $path) {
            $this->assertSame($path, parse_url(route($routeName), PHP_URL_PATH), $routeName);
        }
    }
}
