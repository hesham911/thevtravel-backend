<?php

namespace App\Filament\Resources\DriverResource\Actions;

use App\Actions\Transportation\ApplyDriverSettlementOffset;
use App\Actions\Transportation\CloseDriverMonthlyStatement;
use App\Actions\Transportation\RecordDriverCashHandover;
use App\Actions\Transportation\RecordDriverCommissionPayment;
use App\Actions\Transportation\ReverseDriverCashHandover;
use App\Actions\Transportation\ReverseDriverSettlementEntry;
use App\DTOs\Transportation\DriverBalances;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\DriverCashHandover;
use App\Models\DriverMonthlyStatement;
use App\Models\DriverSettlementEntry;
use App\Services\Transportation\DriverLedger;
use App\Support\Transportation\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * The settlement buttons shared by the driver's financial screens.
 *
 * One definition per operation, used by the driver page, the handover
 * history and the monthly statement, so no two screens can offer different
 * rules for the same posting.
 *
 * Every modal shows the live headroom — what can be handed over, offset or
 * paid right now — because the limits are the whole point of the screen, and
 * an administrator who can see them does not have to discover them by being
 * refused. The figure is advisory: the domain action re-reads it under a row
 * lock, so a stale page cannot post past a limit that has since moved.
 *
 * Each handler sends an idempotency key derived once per opened modal, so a
 * double-clicked button or a replayed Livewire request posts exactly once.
 *
 * Nothing here writes to the ledger. Every posting goes through
 * App\Actions\Transportation, which re-checks the permission, re-checks the
 * balance under a lock, writes the activity trail and re-derives the
 * statement status.
 */
class DriverSettlementActions
{
    public static function recordHandover(?DriverMonthlyStatement $statement = null): Action
    {
        return Action::make('recordCashHandover')
            ->label(__('admin.transportation_finance.action_record_handover'))
            ->icon(Heroicon::OutlinedInboxArrowDown)
            ->color('success')
            ->modalDescription(__('admin.transportation_finance.action_record_handover_description'))
            ->schema(fn (Driver $record): array => [
                Placeholder::make('outstanding')
                    ->label(__('admin.transportation_finance.field_company_receivable'))
                    ->content(fn (): string => Money::formatWithCurrency(self::balances($record)->companyReceivable))
                    ->helperText(__('admin.transportation_finance.handover_not_commission_hint')),

                TextInput::make('amount_usd')
                    ->label(__('admin.transportation_finance.field_handover_amount'))
                    ->helperText(fn (): string => __('admin.transportation_finance.handover_amount_helper', [
                        'outstanding' => Money::formatWithCurrency(self::balances($record)->companyReceivable),
                    ]))
                    ->numeric()
                    ->prefix('$')
                    ->required()
                    ->minValue(0.01)
                    ->maxValue(fn (): float => (float) self::balances($record)->companyReceivable),

                DateTimePicker::make('handed_over_at')
                    ->label(__('admin.transportation_finance.field_handed_over_at'))
                    ->seconds(false)
                    ->default(now())
                    ->required(),

                TextInput::make('reference')
                    ->label(__('admin.transportation_finance.field_handover_reference'))
                    ->maxLength(120),

                Textarea::make('notes')
                    ->label(__('admin.transportation_finance.field_handover_notes'))
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->visible(fn (Driver $record): bool => self::can('create', DriverCashHandover::class)
                && self::periodAcceptsPostings($statement))
            ->action(function (Driver $record, array $data) use ($statement): void {
                self::run(
                    'create',
                    DriverCashHandover::class,
                    fn (Admin $admin) => app(RecordDriverCashHandover::class)->handle(
                        $record,
                        $admin,
                        [...$data, 'idempotency_key' => self::idempotencyKey('handover')],
                        $statement,
                    ),
                    __('admin.transportation_finance.notification_handover_recorded'),
                );
            });
    }

    public static function applyOffset(?DriverMonthlyStatement $statement = null): Action
    {
        return Action::make('applySettlementOffset')
            ->label(__('admin.transportation_finance.action_apply_offset'))
            ->icon(Heroicon::OutlinedArrowsRightLeft)
            ->color('info')
            ->modalDescription(__('admin.transportation_finance.action_apply_offset_description'))
            ->schema(fn (Driver $record): array => [
                Placeholder::make('balances')
                    ->label(__('admin.transportation_finance.section_current_balances'))
                    ->content(function () use ($record): string {
                        $balances = self::balances($record);

                        return sprintf(
                            '%s: %s · %s: %s',
                            __('admin.transportation_finance.field_company_receivable'),
                            Money::formatWithCurrency($balances->companyReceivable),
                            __('admin.transportation_finance.field_driver_payable'),
                            Money::formatWithCurrency($balances->driverPayable),
                        );
                    }),

                TextInput::make('amount_usd')
                    ->label(__('admin.transportation_finance.field_offset_amount'))
                    ->helperText(fn (): string => __('admin.transportation_finance.offset_amount_helper', [
                        'available' => Money::formatWithCurrency(self::balances($record)->offsettableAmount()),
                    ]))
                    ->numeric()
                    ->prefix('$')
                    ->required()
                    ->minValue(0.01)
                    // The cap is the smaller of the two balances: an offset
                    // larger than either would push one of them negative.
                    ->default(fn (): string => self::balances($record)->offsettableAmount())
                    ->maxValue(fn (): float => (float) self::balances($record)->offsettableAmount()),

                DateTimePicker::make('settled_at')
                    ->label(__('admin.transportation_finance.field_settled_at'))
                    ->seconds(false)
                    ->default(now())
                    ->required(),

                TextInput::make('reference')
                    ->label(__('admin.transportation_finance.field_settlement_reference'))
                    ->maxLength(120),

                Textarea::make('notes')
                    ->label(__('admin.transportation_finance.field_settlement_notes'))
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->visible(fn (Driver $record): bool => self::can('create', DriverSettlementEntry::class)
                && self::periodAcceptsPostings($statement)
                // Hidden when there is nothing to offset: both balances have
                // to be positive for the operation to mean anything.
                && Money::isPositive(self::balances($record)->offsettableAmount()))
            ->action(function (Driver $record, array $data) use ($statement): void {
                self::run(
                    'create',
                    DriverSettlementEntry::class,
                    fn (Admin $admin) => app(ApplyDriverSettlementOffset::class)->handle(
                        $record,
                        $admin,
                        [...$data, 'idempotency_key' => self::idempotencyKey('offset')],
                        $statement,
                    ),
                    __('admin.transportation_finance.notification_offset_applied'),
                );
            });
    }

    public static function recordCommissionPayment(?DriverMonthlyStatement $statement = null): Action
    {
        return Action::make('recordCommissionPayment')
            ->label(__('admin.transportation_finance.action_record_commission_payment'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('primary')
            ->modalDescription(__('admin.transportation_finance.action_record_commission_payment_description'))
            ->schema(fn (Driver $record): array => [
                Placeholder::make('outstanding')
                    ->label(__('admin.transportation_finance.field_driver_payable'))
                    ->content(fn (): string => Money::formatWithCurrency(self::balances($record)->driverPayable))
                    ->helperText(__('admin.transportation_finance.driver_payable_helper')),

                TextInput::make('amount_usd')
                    ->label(__('admin.transportation_finance.field_commission_payment_amount'))
                    ->helperText(fn (): string => __('admin.transportation_finance.commission_payment_helper', [
                        'outstanding' => Money::formatWithCurrency(self::balances($record)->driverPayable),
                    ]))
                    ->numeric()
                    ->prefix('$')
                    ->required()
                    ->minValue(0.01)
                    ->maxValue(fn (): float => (float) self::balances($record)->driverPayable),

                DateTimePicker::make('settled_at')
                    ->label(__('admin.transportation_finance.field_settled_at'))
                    ->seconds(false)
                    ->default(now())
                    ->required(),

                TextInput::make('reference')
                    ->label(__('admin.transportation_finance.field_settlement_reference'))
                    ->maxLength(120),

                Textarea::make('notes')
                    ->label(__('admin.transportation_finance.field_settlement_notes'))
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->visible(fn (Driver $record): bool => self::can('create', DriverSettlementEntry::class)
                && self::periodAcceptsPostings($statement)
                && Money::isPositive(self::balances($record)->driverPayable))
            ->action(function (Driver $record, array $data) use ($statement): void {
                self::run(
                    'create',
                    DriverSettlementEntry::class,
                    fn (Admin $admin) => app(RecordDriverCommissionPayment::class)->handle(
                        $record,
                        $admin,
                        [...$data, 'idempotency_key' => self::idempotencyKey('commission')],
                        $statement,
                    ),
                    __('admin.transportation_finance.notification_commission_paid'),
                );
            });
    }

    /** The reversal button on a handover row. */
    public static function reverseHandover(): Action
    {
        return Action::make('reverseHandover')
            ->label(__('admin.transportation_finance.action_reverse_handover'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->modalDescription(__('admin.transportation_finance.action_reverse_handover_description'))
            ->schema([
                Textarea::make('reason')
                    ->label(__('admin.transportation_finance.field_reversal_reason'))
                    ->rows(3)
                    ->required()
                    ->maxLength(1000),
            ])
            ->visible(fn (DriverCashHandover $record): bool => self::can('reverse', $record)
                && $record->canBeReversed())
            ->action(function (DriverCashHandover $record, array $data): void {
                self::run(
                    'reverse',
                    $record,
                    fn (Admin $admin) => app(ReverseDriverCashHandover::class)->handle($record, $admin, $data['reason']),
                    __('admin.transportation_finance.notification_handover_reversed'),
                );
            });
    }

    /** The reversal button on an offset or commission-payment row. */
    public static function reverseSettlementEntry(): Action
    {
        return Action::make('reverseSettlementEntry')
            ->label(__('admin.transportation_finance.action_reverse_entry'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->modalDescription(__('admin.transportation_finance.action_reverse_entry_description'))
            ->schema([
                Textarea::make('reason')
                    ->label(__('admin.transportation_finance.field_reversal_reason'))
                    ->rows(3)
                    ->required()
                    ->maxLength(1000),
            ])
            ->visible(fn (DriverSettlementEntry $record): bool => self::can('reverse', $record)
                && $record->canBeReversed())
            ->action(function (DriverSettlementEntry $record, array $data): void {
                self::run(
                    'reverse',
                    $record,
                    fn (Admin $admin) => app(ReverseDriverSettlementEntry::class)->handle($record, $admin, $data['reason']),
                    __('admin.transportation_finance.notification_entry_reversed'),
                );
            });
    }

    /**
     * Locks the period. The modal says what closing does and does not mean,
     * and warns when money is still outstanding — but never refuses, because
     * closing a month with a balance carrying forward is normal.
     */
    public static function closeStatement(DriverMonthlyStatement $statement): Action
    {
        return Action::make('closeStatement')
            ->label(__('admin.transportation_finance.action_close_statement'))
            ->icon(Heroicon::OutlinedLockClosed)
            ->color('gray')
            ->modalDescription(__('admin.transportation_finance.action_close_statement_description'))
            ->schema([
                Placeholder::make('outstanding_warning')
                    ->hiddenLabel()
                    ->content(__('admin.transportation_finance.statement_outstanding_notice'))
                    ->visible(fn (): bool => app(CloseDriverMonthlyStatement::class)
                        ->wouldLeaveOutstandingBalance($statement)),

                Textarea::make('notes')
                    ->label(__('admin.transportation_finance.field_statement_notes'))
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->visible(fn (): bool => self::can('close', $statement) && ! $statement->isClosed())
            ->action(function (array $data) use ($statement): void {
                self::run(
                    'close',
                    $statement,
                    fn (Admin $admin) => app(CloseDriverMonthlyStatement::class)->handle(
                        $statement,
                        $admin,
                        $data['notes'] ?? null,
                    ),
                    __('admin.transportation_finance.notification_statement_closed'),
                );
            });
    }

    private static function balances(Driver $driver): DriverBalances
    {
        return app(DriverLedger::class)->balances($driver);
    }

    /** No statement means "not tied to a period", which always accepts postings. */
    private static function periodAcceptsPostings(?DriverMonthlyStatement $statement): bool
    {
        return $statement === null || $statement->acceptsPostings();
    }

    /**
     * One key per posting attempt. Generated per call rather than stored, so
     * a resubmission of the same already-processed Livewire request carries
     * the key the ledger has already seen and is refused there.
     */
    private static function idempotencyKey(string $prefix): string
    {
        return $prefix.'-'.Str::uuid()->toString();
    }

    /**
     * @param  callable(Admin): mixed  $handler
     */
    private static function run(string $ability, mixed $subject, callable $handler, string $successMessage): void
    {
        $admin = auth('admin')->user();

        if ($admin === null || ! $admin->can($ability, $subject)) {
            Notification::make()
                ->title(__('admin.transportation_finance.notification_unauthorized'))
                ->danger()
                ->send();

            return;
        }

        try {
            $handler($admin);
        } catch (TransportationFinanceException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title($successMessage)
            ->success()
            ->send();
    }

    private static function can(string $ability, mixed $subject): bool
    {
        return (bool) auth('admin')->user()?->can($ability, $subject);
    }
}
