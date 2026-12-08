<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\ContactMessageStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Filament\Widgets\FinancialOverview;
use App\Filament\Widgets\OperationalOverview;
use App\Filament\Widgets\ReconciliationOverview;
use App\Filament\Widgets\UpcomingDepartures;
use App\Models\Admin;
use App\Models\ContactMessage;
use App\Services\Analytics\TodayWebsiteVisits;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The admin dashboard: its stat cards.
 *
 * "Today" throughout is the app's calendar day (config('app.timezone')),
 * pinned here with Carbon::setTestNow so the boundaries are exercised
 * rather than assumed. Google Analytics is never called: the visits card
 * reads TodayWebsiteVisits, which is swapped for a fake in every test.
 */
class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesPermissionsSeeder::class);

        Carbon::setTestNow(Carbon::parse('2026-09-16 10:30:00', config('app.timezone')));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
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

    private function superAdmin(): Admin
    {
        return $this->adminWithRole('super_admin', AdminType::SuperAdmin);
    }

    /**
     * An admin holding exactly these permissions, granted directly rather
     * than through a seeded role, so a test can model any subset.
     *
     * @param  array<int, string>  $permissions
     */
    private function adminWithPermissions(array $permissions): Admin
    {
        $admin = Admin::factory()->create([
            'status' => AccountStatus::Active,
            'type' => AdminType::Admin,
            'password' => Hash::make('password'),
        ]);
        $admin->givePermissionTo($permissions);

        return $admin;
    }

    private function fakeVisits(?int $sessions): void
    {
        $fake = $this->mock(TodayWebsiteVisits::class);
        $fake->shouldReceive('sessions')->andReturn($sessions);
    }

    /**
     * The stats a widget would render for the acting admin, keyed by label.
     *
     * @return array<string, Stat>
     */
    private function stats(): array
    {
        $widget = new DashboardStatsOverview;
        $method = new ReflectionMethod($widget, 'getStats');

        return collect($method->invoke($widget))
            ->mapWithKeys(fn (Stat $stat): array => [(string) $stat->getLabel() => $stat])
            ->all();
    }

    // ─── The page ────────────────────────────────────────────────────────────

    public function test_the_dashboard_renders_for_a_super_admin(): void
    {
        $this->fakeVisits(12);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(Dashboard::class)
            ->assertOk()
            ->assertSeeLivewire(DashboardStatsOverview::class);
    }

    /**
     * The whole page over HTTP, theme and layout included. The widget is
     * lazy-loaded by Filament, so its body is asserted through the Livewire
     * tests below; here the page must embed exactly ours.
     */
    public function test_the_dashboard_page_responds_ok_over_http_with_its_widget_and_no_stock_cards(): void
    {
        $this->fakeVisits(null);

        $response = $this->actingAs($this->superAdmin(), 'admin')
            ->get(Dashboard::getUrl())
            ->assertOk();

        $html = html_entity_decode($response->getContent());

        $this->assertStringContainsString(DashboardStatsOverview::class, $html);
        $this->assertStringNotContainsString(AccountWidget::class, $html);
        $this->assertStringNotContainsString(FilamentInfoWidget::class, $html);
    }

    public function test_the_dashboard_prioritizes_operations_and_financials_before_support(): void
    {
        $this->assertSame(
            [OperationalOverview::class, UpcomingDepartures::class, FinancialOverview::class, ReconciliationOverview::class, DashboardStatsOverview::class],
            (new Dashboard)->getWidgets(),
        );
    }

    public function test_filaments_stock_account_and_info_widgets_are_not_registered_on_the_panel(): void
    {
        $this->assertNotContains(AccountWidget::class, Filament::getPanel('admin')->getWidgets());
        $this->assertNotContains(FilamentInfoWidget::class, Filament::getPanel('admin')->getWidgets());
    }

    // ─── Support messages ────────────────────────────────────────────────────

    public function test_support_messages_shows_the_total_inbox_with_the_new_count_as_its_description(): void
    {
        $this->fakeVisits(0);
        $this->actingAs($this->superAdmin(), 'admin');

        ContactMessage::factory()->count(3)->create(['created_at' => now()->subDays(10)]);
        ContactMessage::factory()->replied()->create();
        ContactMessage::factory()->spam()->create();
        ContactMessage::factory()->create(['status' => ContactMessageStatus::Closed]);

        $stat = $this->stats()[__('admin.dashboard.support_messages')];

        $this->assertSame(6, $stat->getValue());
        $this->assertSame(__('admin.dashboard.support_messages_new', ['count' => 3]), (string) $stat->getDescription());
    }

    // ─── Visits today ────────────────────────────────────────────────────────

    public function test_visits_today_shows_the_sessions_reported_by_analytics(): void
    {
        $this->fakeVisits(42);
        $this->actingAs($this->superAdmin(), 'admin');

        $stat = $this->stats()[__('admin.dashboard.today_visits')];

        $this->assertSame(42, $stat->getValue());
        $this->assertNull($stat->getDescription());
    }

    public function test_visits_today_shows_a_real_zero_as_zero(): void
    {
        $this->fakeVisits(0);
        $this->actingAs($this->superAdmin(), 'admin');

        $stat = $this->stats()[__('admin.dashboard.today_visits')];

        $this->assertSame(0, $stat->getValue());
        $this->assertNull($stat->getDescription());
    }

    public function test_visits_today_shows_a_dash_and_an_unavailable_note_when_analytics_cannot_be_read(): void
    {
        $this->fakeVisits(null);
        $this->actingAs($this->superAdmin(), 'admin');

        $stat = $this->stats()[__('admin.dashboard.today_visits')];

        $this->assertSame('—', $stat->getValue());
        $this->assertSame(__('admin.dashboard.analytics_unavailable'), (string) $stat->getDescription());
    }

    public function test_the_dashboard_still_renders_when_analytics_is_unavailable(): void
    {
        $this->fakeVisits(null);

        Livewire::actingAs($this->superAdmin(), 'admin')
            ->test(DashboardStatsOverview::class)
            ->assertOk()
            ->assertSee(__('admin.dashboard.analytics_unavailable'));
    }

    // ─── Authorization ───────────────────────────────────────────────────────

    public function test_an_admin_with_reports_view_only_sees_the_visits_stat(): void
    {
        // reports.view only: can see traffic, cannot open Messages.
        $this->fakeVisits(5);
        $this->actingAs($this->adminWithPermissions(['reports.view']), 'admin');

        $labels = array_keys($this->stats());

        $this->assertNotContains(__('admin.dashboard.support_messages'), $labels);
        $this->assertContains(__('admin.dashboard.today_visits'), $labels);
    }

    /**
     * The seeded content manager is a website content role: it keeps the
     * support inbox, which is its own contact_messages.* family, and reaches
     * neither the traffic report nor anything else on this widget.
     */
    public function test_a_content_manager_sees_support_messages_but_not_visits(): void
    {
        $this->fakeVisits(5);
        $this->actingAs($this->adminWithRole('content_manager'), 'admin');

        $labels = array_keys($this->stats());

        $this->assertContains(__('admin.dashboard.support_messages'), $labels);
        $this->assertNotContains(__('admin.dashboard.today_visits'), $labels);
    }

    public function test_the_stats_widget_is_hidden_from_an_admin_who_can_open_none_of_its_targets(): void
    {
        $this->actingAs($this->adminWithPermissions(['admins.view', 'settings.view']), 'admin');

        $this->assertFalse(DashboardStatsOverview::canView());
    }

    // ─── Localisation ────────────────────────────────────────────────────────

    public function test_every_dashboard_label_is_translated_in_both_locales(): void
    {
        $keys = [
            'support_messages', 'today_visits', 'analytics_unavailable',
        ];

        foreach ($keys as $key) {
            foreach (['en', 'ar'] as $locale) {
                $fullKey = "admin.dashboard.{$key}";

                $this->assertNotSame($fullKey, __($fullKey, locale: $locale), "Missing {$locale} label for {$key}.");
            }
        }

        $this->assertSame('زيارات اليوم', __('admin.dashboard.today_visits', locale: 'ar'));
        $this->assertSame('Visits Today', __('admin.dashboard.today_visits', locale: 'en'));
    }
}
