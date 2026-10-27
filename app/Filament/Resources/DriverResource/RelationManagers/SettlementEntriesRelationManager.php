<?php

namespace App\Filament\Resources\DriverResource\RelationManagers;

use App\Enums\Transportation\SettlementEntryType;
use App\Filament\Resources\DriverResource\Actions\DriverSettlementActions;
use App\Models\DriverSettlementEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Offsets, commission payments and their reversals — the settlement side of
 * the driver's account, newest first.
 *
 * Cash received FROM the driver is deliberately not in this list: that is a
 * handover and has its own history. Keeping them apart on screen mirrors
 * keeping them apart in storage, so nobody reads a commission payment as a
 * handover or the other way round.
 *
 * Append-only, like the handover ledger: a mistake is corrected by posting a
 * reversal, which leaves both entries visible.
 */
class SettlementEntriesRelationManager extends RelationManager
{
    protected static string $relationship = 'settlementEntries';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.transportation_finance.section_settlement_entries');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('entry_type')
                    ->label(__('admin.transportation_finance.field_entry_type'))
                    ->badge()
                    ->formatStateUsing(fn (SettlementEntryType $state): string => $state->label())
                    ->color(fn (SettlementEntryType $state): string => $state->color()),
                TextColumn::make('amount_usd')
                    ->label(__('admin.transportation_finance.field_offset_amount'))
                    ->money('USD')
                    ->sortable(),
                TextColumn::make('settled_at')
                    ->label(__('admin.transportation_finance.field_settled_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('recordedBy.name')
                    ->label(__('admin.transportation_finance.field_recorded_by'))
                    ->placeholder('-'),
                TextColumn::make('reference')
                    ->label(__('admin.transportation_finance.field_settlement_reference'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('reverses_entry_id')
                    ->label(__('admin.transportation_finance.field_reverses_entry'))
                    ->placeholder('-')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : '#'.$state),
                TextColumn::make('statement.id')
                    ->label(__('admin.transportation_finance.field_statement_month'))
                    ->formatStateUsing(fn (DriverSettlementEntry $record): string => $record->statement?->periodLabel() ?? '-')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes')
                    ->label(__('admin.transportation_finance.field_settlement_notes'))
                    ->limit(30)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('entry_type')
                    ->label(__('admin.transportation_finance.field_entry_type'))
                    ->options(SettlementEntryType::options()),
            ])
            ->headerActions([
                DriverSettlementActions::applyOffset()
                    ->record(fn (): Model => $this->getOwnerRecord()),
                DriverSettlementActions::recordCommissionPayment()
                    ->record(fn (): Model => $this->getOwnerRecord()),
            ])
            ->recordActions([
                DriverSettlementActions::reverseSettlementEntry(),
            ])
            ->emptyStateHeading(__('admin.transportation_finance.settlement_history_empty'))
            ->defaultSort('settled_at', 'desc')
            ->paginated([10, 25, 50]);
    }
}
