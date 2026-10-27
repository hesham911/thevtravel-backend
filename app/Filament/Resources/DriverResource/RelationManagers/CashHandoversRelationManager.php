<?php

namespace App\Filament\Resources\DriverResource\RelationManagers;

use App\Enums\Transportation\CashHandoverEntryType;
use App\Filament\Resources\DriverResource\Actions\DriverSettlementActions;
use App\Models\DriverCashHandover;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The driver's chronological cash-handover history, newest first — every
 * amount the company received from them, and every reversal that corrected
 * an entry.
 *
 * Reversals are shown in the same list rather than hidden, because a list
 * that quietly omits them would not add up to the balance. Each one names
 * the entry it undoes.
 *
 * No edit, no delete: the ledger is append-only, and the only action on a
 * row is to post a reversal against it.
 */
class CashHandoversRelationManager extends RelationManager
{
    protected static string $relationship = 'cashHandovers';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('admin.transportation_finance.section_handovers');
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('entry_type')
                    ->label(__('admin.transportation_finance.field_entry_type'))
                    ->badge()
                    ->formatStateUsing(fn (CashHandoverEntryType $state): string => $state->label())
                    ->color(fn (CashHandoverEntryType $state): string => $state->color()),
                TextColumn::make('amount_usd')
                    ->label(__('admin.transportation_finance.field_handover_amount'))
                    ->money('USD')
                    ->sortable(),
                TextColumn::make('handed_over_at')
                    ->label(__('admin.transportation_finance.field_handed_over_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('receivedBy.name')
                    ->label(__('admin.transportation_finance.field_received_by'))
                    ->placeholder('-'),
                TextColumn::make('reference')
                    ->label(__('admin.transportation_finance.field_handover_reference'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('reverses_handover_id')
                    ->label(__('admin.transportation_finance.field_reverses_entry'))
                    ->placeholder('-')
                    ->formatStateUsing(fn (?int $state): string => $state === null ? '-' : '#'.$state),
                TextColumn::make('statement.id')
                    ->label(__('admin.transportation_finance.field_statement_month'))
                    ->formatStateUsing(fn (DriverCashHandover $record): string => $record->statement?->periodLabel() ?? '-')
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('notes')
                    ->label(__('admin.transportation_finance.field_handover_notes'))
                    ->limit(30)
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('entry_type')
                    ->label(__('admin.transportation_finance.field_entry_type'))
                    ->options(CashHandoverEntryType::options()),
            ])
            ->headerActions([
                DriverSettlementActions::recordHandover()
                    // The owner record is the driver whose ledger this is.
                    ->record(fn (): Model => $this->getOwnerRecord()),
            ])
            ->recordActions([
                DriverSettlementActions::reverseHandover(),
            ])
            ->emptyStateHeading(__('admin.transportation_finance.handover_history_empty'))
            ->defaultSort('handed_over_at', 'desc')
            ->paginated([10, 25, 50]);
    }
}
