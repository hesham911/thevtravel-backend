<?php

namespace App\Filament\Resources\TourGuideResource\RelationManagers;

use App\Filament\Resources\JourneyDepartureResource;
use App\Models\JourneyDeparture;
use App\Support\Pricing\Egp;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The departures this guide has been put on — which is also their financial
 * history, because each one carries the lump sum agreed for it and whether
 * the company has paid it.
 *
 * Departures, not bookings: a guide who takes three merged parties around on
 * one day appears once, owed one fee. Listing it per booking showed the same
 * obligation three times and read as three debts.
 *
 * Read-only: a guide is assigned from the departure, through the action that
 * records the agreement, never by editing a row in a list. The only action is
 * a link through to the departure itself.
 */
class JourneyDeparturesRelationManager extends RelationManager
{
    protected static string $relationship = 'journeyDepartures';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.journey_departures.plural_label');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.journey_departures.reference'))
                    ->searchable(),
                TextColumn::make('journey.title')
                    ->label(__('admin.journey_bookings.journey'))
                    ->limit(30),
                TextColumn::make('departure_date')
                    ->label(__('admin.journey_departures.departure_date'))
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.journey_departures.status'))
                    ->badge()
                    ->formatStateUsing(fn ($state): string => $state->label())
                    ->color(fn ($state): string => $state->color()),
                TextColumn::make('bookings_count')
                    ->label(__('admin.journey_departures.bookings_covered'))
                    ->counts('bookings'),
                TextColumn::make('agreed_guide_fee_egp')
                    ->label(__('admin.journey_departures.field_agreed_guide_fee_egp'))
                    ->formatStateUsing(fn (?string $state): string => $state === null
                        ? '-'
                        : Egp::formatWithCurrency($state))
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
                IconColumn::make('tour_guide_paid_at')
                    ->label(__('admin.journey_bookings.tour_guide_payment_status'))
                    ->boolean()
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (JourneyDeparture $record): string => JourneyDepartureResource::getUrl('view', ['record' => $record])),
            ])
            ->defaultSort('departure_date', 'desc');
    }
}
