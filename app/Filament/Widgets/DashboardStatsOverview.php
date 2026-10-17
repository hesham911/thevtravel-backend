<?php

namespace App\Filament\Widgets;

use App\Enums\ContactMessageStatus;
use App\Filament\Pages\WebsiteAnalyticsReportPage;
use App\Filament\Resources\BookingResource;
use App\Filament\Resources\ContactMessageResource;
use App\Filament\Resources\JobApplicationResource;
use App\Models\Booking;
use App\Models\ContactMessage;
use App\Models\JobApplication;
use App\Services\Analytics\TodayWebsiteVisits;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

/**
 * The dashboard's headline numbers: today's bookings and job applications,
 * the support inbox and today's website visits.
 *
 * Each stat is shown only to an admin who could open the resource/page it
 * links to, using that resource's own authorization — the counts are a
 * shortcut into those screens, never a way around them. "Today" for the
 * database stats is the app's calendar day (config('app.timezone'));
 * visits come from GA4 in the property's reporting timezone, see
 * TodayWebsiteVisits.
 */
class DashboardStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    /**
     * No polling: every tick would re-run the count queries for nothing.
     * The numbers refresh with the page.
     */
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return BookingResource::canViewAny()
            || JobApplicationResource::canViewAny()
            || ContactMessageResource::canViewAny()
            || WebsiteAnalyticsReportPage::canAccess();
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        return array_values(array_filter([
            BookingResource::canViewAny() ? $this->todayBookingsStat() : null,
            JobApplicationResource::canViewAny() ? $this->todayApplicationsStat() : null,
            ContactMessageResource::canViewAny() ? $this->supportMessagesStat() : null,
            WebsiteAnalyticsReportPage::canAccess() ? $this->todayVisitsStat() : null,
        ]));
    }

    /**
     * Bookings whose scheduled slot falls today, whatever their status — the
     * Bookings list itself makes no status cut, so neither does the count.
     */
    private function todayBookingsStat(): Stat
    {
        [$start, $end] = self::todayBoundaries();

        $count = Booking::query()
            ->whereBetween('scheduled_at', [$start, $end])
            ->count();

        return Stat::make(__('admin.dashboard.today_bookings'), $count)
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('primary')
            ->url(BookingResource::getUrl('index'));
    }

    /**
     * Applications submitted today. A job application is written once at
     * submission and its created_at is never touched by admin review, so it
     * is the submission timestamp.
     */
    private function todayApplicationsStat(): Stat
    {
        [$start, $end] = self::todayBoundaries();

        $count = JobApplication::query()
            ->whereBetween('created_at', [$start, $end])
            ->count();

        return Stat::make(__('admin.dashboard.today_applications'), $count)
            ->icon(Heroicon::OutlinedBriefcase)
            ->color('info')
            ->url(JobApplicationResource::getUrl('index'));
    }

    /**
     * The whole (non-trashed) support inbox, with the untouched `new`
     * messages called out underneath.
     */
    private function supportMessagesStat(): Stat
    {
        $total = ContactMessage::query()->count();

        $new = ContactMessage::query()
            ->where('status', ContactMessageStatus::New)
            ->count();

        return Stat::make(__('admin.dashboard.support_messages'), $total)
            ->description(__('admin.dashboard.support_messages_new', ['count' => $new]))
            ->descriptionIcon(Heroicon::OutlinedEnvelope)
            ->color($new > 0 ? 'warning' : 'gray')
            ->url(ContactMessageResource::getUrl('index'));
    }

    /**
     * Today's GA4 sessions. When the figure cannot be read — integration
     * off, credentials missing, Google unreachable — the card says so
     * rather than pretending nobody visited.
     */
    private function todayVisitsStat(): Stat
    {
        $sessions = app(TodayWebsiteVisits::class)->sessions();

        $stat = Stat::make(__('admin.dashboard.today_visits'), $sessions ?? '—')
            ->icon(Heroicon::OutlinedChartBar)
            ->url(WebsiteAnalyticsReportPage::getUrl());

        if ($sessions === null) {
            return $stat
                ->description(__('admin.dashboard.analytics_unavailable'))
                ->descriptionIcon(Heroicon::OutlinedExclamationTriangle)
                ->color('gray');
        }

        return $stat->color('success');
    }

    /**
     * Start and end of the current calendar day in the app timezone, the
     * same boundaries TodayBookingsTable uses.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function todayBoundaries(): array
    {
        return [now()->startOfDay(), now()->endOfDay()];
    }
}
