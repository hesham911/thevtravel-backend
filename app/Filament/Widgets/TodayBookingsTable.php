<?php

namespace App\Filament\Widgets;

use App\Enums\BookingStatus;
use App\Filament\Resources\BookingResource;
use App\Models\Booking;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Today's bookings, earliest slot first, with a shortcut into the existing
 * Booking view/edit pages. Visible only to an admin who could open the
 * Bookings resource, and the row actions defer to that resource's own
 * authorization for each record.
 */
class TodayBookingsTable extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return BookingResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('admin.dashboard.today_bookings'))
            ->query(fn (): Builder => $this->todayBookingsQuery())
            ->defaultSort('scheduled_at', 'asc')
            ->columns([
                TextColumn::make('scheduled_at')
                    ->label(__('admin.dashboard.column_time'))
                    ->time('H:i'),
                TextColumn::make('full_name')
                    ->label(__('admin.cms.field_full_name')),
                TextColumn::make('email')
                    ->label(__('admin.cms.field_email')),
                TextColumn::make('phone_number')
                    ->label(__('admin.cms.field_phone_number')),
                TextColumn::make('status')
                    ->label(__('admin.cms.field_status'))
                    ->badge()
                    ->formatStateUsing(fn (BookingStatus $state): string => self::statusLabel($state))
                    ->color(fn (BookingStatus $state): string => self::statusColor($state)),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (Booking $record): string => BookingResource::getUrl('view', ['record' => $record]))
                    ->visible(fn (Booking $record): bool => BookingResource::canView($record)),
                EditAction::make()
                    ->url(fn (Booking $record): string => BookingResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (Booking $record): bool => BookingResource::canEdit($record)),
            ])
            ->emptyStateHeading(__('admin.dashboard.no_bookings_today'))
            ->emptyStateIcon(Heroicon::OutlinedCalendarDays)
            ->paginated(false);
    }

    /**
     * Only the rows whose scheduled slot falls inside today's app-timezone
     * calendar day. No relation is rendered, so nothing is eager-loaded.
     */
    private function todayBookingsQuery(): Builder
    {
        [$start, $end] = DashboardStatsOverview::todayBoundaries();

        return Booking::query()
            ->whereBetween('scheduled_at', [$start, $end]);
    }

    /**
     * The same status wording and colours the Bookings resource uses, so
     * a badge reads identically on the dashboard and on the list.
     */
    private static function statusLabel(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Pending => __('admin.cms.booking_status_pending'),
            BookingStatus::Confirmed => __('admin.cms.booking_status_confirmed'),
            BookingStatus::Cancelled => __('admin.cms.booking_status_cancelled'),
            BookingStatus::Completed => __('admin.cms.booking_status_completed'),
        };
    }

    private static function statusColor(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Pending => 'warning',
            BookingStatus::Confirmed => 'success',
            BookingStatus::Cancelled => 'danger',
            BookingStatus::Completed => 'gray',
        };
    }
}
