<?php

namespace Tests\Feature\Admin;

use App\Enums\AccountStatus;
use App\Enums\AdminType;
use App\Enums\BookingStatus;
use App\Enums\ContactMessageStatus;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\BookingResource;
use App\Filament\Widgets\DashboardStatsOverview;
use App\Filament\Widgets\TodayBookingsTable;
use App\Models\Admin;
use App\Models\Booking;
use App\Models\ContactMessage;
use App\Models\JobApplication;
use App\Services\Analytics\TodayWebsiteVisits;
use Database\Seeders\RolesPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The admin dashboard: its stat cards and today's-bookings table.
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
            ->assertSeeLivewire(DashboardStatsOverview::class)
            ->assertSeeLivewire(TodayBookingsTable::class);
    }

    /**
     * The whole page over HTTP, theme and layout included. Widgets are
     * lazy-loaded by Filament, so their bodies are asserted through the
     * Livewire tests below; here the page must embed exactly our two.
     */
    public function test_the_dashboard_page_responds_ok_over_http_with_both_widgets_and_no_stock_cards(): void
    {
        $this->fakeVisits(null);

        $response = $this->actingAs($this->superAdmin(), 'admin')
            ->get(Dashboard::getUrl())
            ->assertOk();

        $html = html_entity_decode($response->getContent());

        $this->assertStringContainsString(DashboardStatsOverview::class, $html);
        $this->assertStringContainsString(TodayBookingsTable::class, $html);
        $this->assertStringNotContainsString(AccountWidget::class, $html);
        $this->assertStringNotContainsString(FilamentInfoWidget::class, $html);
    }

    public function test_the_dashboard_lists_only_the_two_operational_widgets(): void
    {
        $this->assertSame(
            [DashboardStatsOverview::class, TodayBookingsTable::class],
            (new Dashboard)->getWidgets(),
        );
    }

    public function test_filaments_stock_account_and_info_widgets_are_not_registered_on_the_panel(): void
    {
        $this->assertNotContains(AccountWidget::class, Filament::getPanel('admin')->getWidgets());
        $this->assertNotContains(FilamentInfoWidget::class, Filament::getPanel('admin')->getWidgets());
    }

    // ─── Today's bookings count ──────────────────────────────────────────────

    public function test_today_bookings_counts_bookings_scheduled_today_only(): void
    {
        $this->fakeVisits(0);
        $this->actingAs($this->superAdmin(), 'admin');

        Booking::factory()->create(['scheduled_at' => '2026-09-16 00:00:00']);
        Booking::factory()->create(['scheduled_at' => '2026-09-16 14:00:00']);
        Booking::factory()->confirmed()->create(['scheduled_at' => '2026-09-16 23:59:59']);
        Booking::factory()->create(['scheduled_at' => '2026-09-15 23:59:59']);
        Booking::factory()->create(['scheduled_at' => '2026-09-17 00:00:00']);

        $this->assertSame(3, $this->stats()[__('admin.dashboard.today_bookings')]->getValue());
    }

    public function test_today_bookings_uses_the_scheduled_slot_not_the_creation_time(): void
    {
        $this->fakeVisits(0);
        $this->actingAs($this->superAdmin(), 'admin');

        // Created today, scheduled next week: not today's booking.
        Booking::factory()->create(['scheduled_at' => '2026-09-23 09:00:00', 'created_at' => now()]);
        // Created last month, scheduled today: is today's booking.
        Booking::factory()->create(['scheduled_at' => '2026-09-16 09:00:00', 'created_at' => now()->subMonth()]);

        $this->assertSame(1, $this->stats()[__('admin.dashboard.today_bookings')]->getValue());
    }

    public function test_today_bookings_links_to_the_bookings_resource(): void
    {
        $this->fakeVisits(0);
        $this->actingAs($this->superAdmin(), 'admin');

        $this->assertSame(
            BookingResource::getUrl('index'),
            $this->stats()[__('admin.dashboard.today_bookings')]->getUrl(),
        );
    }

    // ─── Applications today ──────────────────────────────────────────────────

    public function test_applications_today_counts_submissions_created_today_only(): void
    {
        $this->fakeVisits(0);
        $this->actingAs($this->superAdmin(), 'admin');

        JobApplication::factory()->create(['created_at' => '2026-09-16 00:00:00']);
        JobApplication::factory()->reviewed()->create(['created_at' => '2026-09-16 18:00:00']);
        JobApplication::factory()->create(['created_at' => '2026-09-15 23:59:59']);
        JobApplication::factory()->create(['created_at' => '2026-08-01 12:00:00']);

        $this->assertSame(2, $this->stats()[__('admin.dashboard.today_applications')]->getValue());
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

    // ─── Today's bookings table ──────────────────────────────────────────────

    public function test_the_table_lists_only_todays_bookings_earliest_first(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $late = Booking::factory()->create(['scheduled_at' => '2026-09-16 16:00:00']);
        $early = Booking::factory()->create(['scheduled_at' => '2026-09-16 08:00:00']);
        $noon = Booking::factory()->confirmed()->create(['scheduled_at' => '2026-09-16 12:00:00']);
        $yesterday = Booking::factory()->create(['scheduled_at' => '2026-09-15 12:00:00']);
        $tomorrow = Booking::factory()->create(['scheduled_at' => '2026-09-17 12:00:00']);

        Livewire::test(TodayBookingsTable::class)
            ->assertCanSeeTableRecords([$early, $noon, $late], inOrder: true)
            ->assertCanNotSeeTableRecords([$yesterday, $tomorrow])
            ->assertTableColumnVisible('scheduled_at')
            ->assertTableColumnVisible('full_name')
            ->assertTableColumnVisible('email')
            ->assertTableColumnVisible('phone_number')
            ->assertTableColumnVisible('status')
            ->assertSee($early->full_name)
            ->assertSee(__('admin.cms.booking_status_confirmed'));
    }

    public function test_the_table_shows_a_localised_empty_state_when_nothing_is_booked_today(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        Booking::factory()->create(['scheduled_at' => '2026-09-17 12:00:00']);

        Livewire::test(TodayBookingsTable::class)
            ->assertCountTableRecords(0)
            ->assertSee(__('admin.dashboard.no_bookings_today'));
    }

    public function test_the_table_offers_view_and_edit_actions_that_open_the_booking_resource(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        $booking = Booking::factory()->create(['scheduled_at' => '2026-09-16 12:00:00']);

        Livewire::test(TodayBookingsTable::class)
            ->assertTableActionVisible('view', $booking)
            ->assertTableActionVisible('edit', $booking)
            ->assertTableActionHasUrl('view', BookingResource::getUrl('view', ['record' => $booking]), $booking)
            ->assertTableActionHasUrl('edit', BookingResource::getUrl('edit', ['record' => $booking]), $booking);
    }

    public function test_the_table_renders_todays_bookings_in_a_fixed_number_of_queries(): void
    {
        $this->actingAs($this->superAdmin(), 'admin');

        Booking::factory()->count(8)->sequence(
            fn ($sequence): array => ['scheduled_at' => Carbon::parse('2026-09-16 08:00:00')->addHours($sequence->index)],
        )->create();

        DB::enableQueryLog();
        Livewire::test(TodayBookingsTable::class)->assertCountTableRecords(8);
        $bookingQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'bookings'))
            ->count();
        DB::disableQueryLog();

        // One select for the rows; a per-row relation load would push this to 9+.
        $this->assertLessThanOrEqual(2, $bookingQueries);
    }

    // ─── Authorization ───────────────────────────────────────────────────────

    public function test_an_admin_without_content_view_sees_neither_bookings_nor_applications_stats(): void
    {
        // reports.view only: can see traffic, cannot open Bookings, Job
        // Applications or Messages.
        $this->fakeVisits(5);
        $this->actingAs($this->adminWithPermissions(['reports.view']), 'admin');

        $this->assertFalse(TodayBookingsTable::canView());

        $labels = array_keys($this->stats());

        $this->assertNotContains(__('admin.dashboard.today_bookings'), $labels);
        $this->assertNotContains(__('admin.dashboard.today_applications'), $labels);
        $this->assertNotContains(__('admin.dashboard.support_messages'), $labels);
        $this->assertContains(__('admin.dashboard.today_visits'), $labels);
    }

    /**
     * Bookings and job applications moved out of content.* into their own
     * bookings.* / jobs.* families, so the seeded content manager — a website
     * content role — no longer reaches either. It keeps the support inbox,
     * which is still its own contact_messages.* family.
     */
    public function test_a_content_manager_sees_support_messages_but_not_bookings_applications_or_visits(): void
    {
        $this->fakeVisits(5);
        $this->actingAs($this->adminWithRole('content_manager'), 'admin');

        $this->assertFalse(TodayBookingsTable::canView());

        $labels = array_keys($this->stats());

        $this->assertNotContains(__('admin.dashboard.today_bookings'), $labels);
        $this->assertNotContains(__('admin.dashboard.today_applications'), $labels);
        $this->assertContains(__('admin.dashboard.support_messages'), $labels);
        $this->assertNotContains(__('admin.dashboard.today_visits'), $labels);
    }

    public function test_the_bookings_and_applications_stats_follow_the_dedicated_permissions(): void
    {
        $this->fakeVisits(5);
        $this->actingAs($this->adminWithPermissions(['bookings.view', 'jobs.view']), 'admin');

        $this->assertTrue(TodayBookingsTable::canView());

        $labels = array_keys($this->stats());

        $this->assertContains(__('admin.dashboard.today_bookings'), $labels);
        $this->assertContains(__('admin.dashboard.today_applications'), $labels);
        $this->assertNotContains(__('admin.dashboard.support_messages'), $labels);
        $this->assertNotContains(__('admin.dashboard.today_visits'), $labels);
    }

    public function test_content_view_alone_grants_neither_the_bookings_nor_the_applications_stat(): void
    {
        $this->actingAs($this->adminWithPermissions(['content.view']), 'admin');

        $this->assertFalse(TodayBookingsTable::canView());

        $labels = array_keys($this->stats());

        $this->assertNotContains(__('admin.dashboard.today_bookings'), $labels);
        $this->assertNotContains(__('admin.dashboard.today_applications'), $labels);
    }

    public function test_the_stats_widget_is_hidden_from_an_admin_who_can_open_none_of_its_targets(): void
    {
        $this->actingAs($this->adminWithPermissions(['admins.view', 'settings.view']), 'admin');

        $this->assertFalse(DashboardStatsOverview::canView());
        $this->assertFalse(TodayBookingsTable::canView());
    }

    public function test_a_viewer_without_bookings_update_gets_no_edit_action_in_the_table(): void
    {
        $this->actingAs($this->adminWithPermissions(['bookings.view']), 'admin');

        $booking = Booking::factory()->create([
            'scheduled_at' => '2026-09-16 12:00:00',
            'status' => BookingStatus::Pending,
        ]);

        Livewire::test(TodayBookingsTable::class)
            ->assertTableActionVisible('view', $booking)
            ->assertTableActionHidden('edit', $booking);
    }

    // ─── Localisation ────────────────────────────────────────────────────────

    public function test_every_dashboard_label_is_translated_in_both_locales(): void
    {
        $keys = [
            'today_bookings', 'today_applications', 'support_messages', 'support_messages_new',
            'today_visits', 'analytics_unavailable', 'no_bookings_today', 'column_time',
        ];

        foreach ($keys as $key) {
            foreach (['en', 'ar'] as $locale) {
                $fullKey = "admin.dashboard.{$key}";

                $this->assertNotSame($fullKey, __($fullKey, locale: $locale), "Missing {$locale} label for {$key}.");
            }
        }

        $this->assertSame('حجوزات اليوم', __('admin.dashboard.today_bookings', locale: 'ar'));
        $this->assertSame("Today's Bookings", __('admin.dashboard.today_bookings', locale: 'en'));
    }
}
