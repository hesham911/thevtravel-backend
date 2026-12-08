<?php

namespace App\Filament\Widgets;

use App\Enums\Journeys\JourneyDepartureStatus;
use App\Filament\Resources\JourneyDepartureResource;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Services\Journeys\JourneyOperationalQueries;
use App\Support\Journeys\JourneyLabel;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class UpcomingDepartures extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return JourneyDepartureResource::canViewAny();
    }

    public function table(Table $table): Table
    {
        abort_unless(self::canView(), 403);

        return $table->heading(__('operations.upcoming_departures'))
            ->description(__('operations.today_tomorrow'))
            ->query(JourneyOperationalQueries::nextTwoDays(JourneyDeparture::query())
                ->with(['journey', 'bookings.children', 'driver', 'tourGuide', 'expenses']))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('departure_date')
                ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END', [JourneyDepartureStatus::Completed->value])
                ->orderByRaw('CASE WHEN driver_id IS NULL THEN 0 ELSE 1 END')->orderBy('id'))
            ->paginated([5])->defaultPaginationPageOption(5)
            ->headerActions([Action::make('all')->label(__('operations.all_departures'))->url(JourneyDepartureResource::getUrl('index'))])
            ->recordUrl(fn (JourneyDeparture $record): string => JourneyDepartureResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading(__('operations.no_upcoming'))
            ->columns([
                TextColumn::make('departure_date')->label(__('admin.journey_departures.field_departure_date'))
                    ->formatStateUsing(fn (CarbonInterface|string $state): string => Carbon::parse($state)->translatedFormat('j F Y')),
                TextColumn::make('reference')->label(__('admin.journey_departures.field_reference')),
                TextColumn::make('journey_title')->label(__('admin.journey_departures.field_journey'))
                    ->state(fn (JourneyDeparture $record): string => JourneyLabel::for($record->journey))->limit(36)->wrap(),
                TextColumn::make('parties')->label(__('admin.journey_departures.field_booking_count'))
                    ->state(fn (JourneyDeparture $record): int => $record->eligibleBookings()->count())
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('travellers')->label(__('admin.journey_departures.field_passenger_count'))
                    ->state(fn (JourneyDeparture $record): int => $record->passengerCount()),
                TextColumn::make('vehicle')->label(__('admin.journey_departures.field_vehicle_category'))
                    ->state(fn (JourneyDeparture $record): string => $record->operationalVehicle()?->label() ?? '—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('driver.name')->label(__('admin.journey_departures.field_driver'))->placeholder('—')->limit(22)->wrap(),
                TextColumn::make('guide')->label(__('admin.journey_departures.field_tour_guide'))
                    ->state(fn (JourneyDeparture $record): string => $record->requiresGuideService()
                        ? ($record->tourGuide?->name ?? '—') : __('operations.not_applicable'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('status')->label(__('admin.journey_departures.field_status'))
                    ->formatStateUsing(fn (JourneyDepartureStatus $state): string => $state->label())->badge()
                    ->color(fn (JourneyDepartureStatus $state): string => $state->color()),
                TextColumn::make('readiness')->label(__('admin.journey_departures.readiness_heading'))
                    ->state(fn (JourneyDeparture $record): string => JourneyDepartureResource::readinessLabel($record))
                    ->color(fn (JourneyDeparture $record): string => JourneyDepartureResource::readinessColor($record))->wrap()
                    ->description(fn (JourneyDeparture $record): ?string => app(JourneyDepartureWorkspace::class)->readinessApplies($record)
                        ? implode(' · ', app(JourneyDepartureWorkspace::class)->gaps($record)) : null),
            ]);
    }
}
