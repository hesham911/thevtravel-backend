<?php

namespace App\Filament\Resources\TransportationBookingResource\Actions;

use App\Actions\Transportation\RecordCollectionRefund;
use App\Actions\Transportation\RecordCustomerCollection;
use App\Enums\Transportation\RefundFundingSource;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\TransportationBooking;
use App\Models\TransportationCustomerCollection;
use App\Support\Transportation\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * The booking screen's two financial buttons: recording that the customer
 * paid, and recording money given back afterwards.
 *
 * Both follow the pattern the lifecycle actions already use. `visible()`
 * decides whether the button is worth showing — the administrator holds the
 * permission AND the booking is in a state where the entry makes sense — and
 * the handler then calls the domain action, which checks the permission and
 * every accounting rule again on its own terms. The button is a shortcut to
 * the rule, never the rule itself.
 *
 * Nothing here writes to a model. The collection's amount and collecting
 * driver are decided by the action from the booking, not typed into a form
 * and trusted: the amount must be the agreed fare, and the driver must be
 * the one who ran or is running the trip.
 *
 * @see TransportationBookingActions for the lifecycle buttons
 */
class TransportationCollectionActions
{
    /**
     * Records the fare as collected in cash by the driver.
     *
     * The amount is shown, not editable. There is one full-fare collection
     * per booking and it can only be the agreed price, so a free-text amount
     * would offer a choice that does not exist — and an administrator who
     * believes a different sum changed hands has a discrepancy to resolve,
     * not a figure to type.
     */
    public static function recordCollection(): Action
    {
        return Action::make('recordCustomerCollection')
            ->label(__('admin.transportation_finance.action_record_collection'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalDescription(__('admin.transportation_finance.action_record_collection_description'))
            ->schema(fn (TransportationBooking $record): array => [
                Placeholder::make('collection_amount')
                    ->label(__('admin.transportation_finance.field_collected_amount'))
                    ->content(Money::formatWithCurrency($record->confirmed_price_usd))
                    ->helperText(__('admin.transportation_finance.collection_amount_helper')),

                Placeholder::make('collecting_driver')
                    ->label(__('admin.transportation_finance.field_collecting_driver'))
                    ->content(fn (): string => self::collectingDriverName($record))
                    ->helperText(__('admin.transportation_finance.collection_driver_helper')),

                DateTimePicker::make('collected_at')
                    ->label(__('admin.transportation_finance.field_collected_at'))
                    ->seconds(false)
                    ->default(now())
                    ->required(),

                Textarea::make('notes')
                    ->label(__('admin.transportation_finance.field_collection_notes'))
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->visible(fn (TransportationBooking $record): bool => self::can('create', TransportationCustomerCollection::class)
                && $record->acceptsCollectionRecord()
                && ! $record->hasRecordedCollection())
            ->action(function (TransportationBooking $record, array $data): void {
                self::run(
                    'create',
                    TransportationCustomerCollection::class,
                    fn (Admin $admin) => app(RecordCustomerCollection::class)->handle($record, $admin, [
                        'collected_at' => $data['collected_at'] ?? null,
                        'notes' => $data['notes'] ?? null,
                    ]),
                    __('admin.transportation_finance.notification_collection_recorded'),
                );
            });
    }

    /**
     * Records money given back to the customer from an already-collected
     * fare — the correction a cancellation after collection needs.
     *
     * The funding source is the only question that really matters and is
     * therefore required, with its consequence spelled out in the helper
     * text: company-funded means the driver is still holding the cash.
     */
    public static function recordRefund(): Action
    {
        return Action::make('recordCollectionRefund')
            ->label(__('admin.transportation_finance.action_record_refund'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->modalDescription(__('admin.transportation_finance.action_record_refund_description'))
            ->schema(fn (TransportationBooking $record): array => [
                Placeholder::make('collected_amount')
                    ->label(__('admin.transportation_finance.field_collected_amount'))
                    ->content(fn (): string => Money::formatWithCurrency($record->customerCollection?->amount_usd)),

                TextInput::make('amount_usd')
                    ->label(__('admin.transportation_finance.action_record_refund'))
                    ->numeric()
                    ->prefix('$')
                    ->required()
                    ->minValue(0.01)
                    ->default(fn (): ?string => $record->customerCollection?->outstanding_amount_usd)
                    ->maxValue(fn (): float => (float) Money::of($record->customerCollection?->outstanding_amount_usd)),

                Select::make('funded_by')
                    ->label(__('admin.transportation_finance.refund_funding_driver_cash'))
                    ->helperText(__('admin.transportation_finance.refund_funding_helper'))
                    ->options(RefundFundingSource::options())
                    ->default(RefundFundingSource::DriverCash->value)
                    ->required(),

                DateTimePicker::make('refunded_at')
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
            ->visible(fn (TransportationBooking $record): bool => $record->hasRecordedCollection()
                && self::can('refund', $record->customerCollection))
            ->action(function (TransportationBooking $record, array $data): void {
                $collection = $record->customerCollection;

                if ($collection === null) {
                    return;
                }

                self::run(
                    'refund',
                    $collection,
                    fn (Admin $admin) => app(RecordCollectionRefund::class)->handle($collection, $admin, $data),
                    __('admin.transportation_finance.notification_refund_recorded'),
                );
            });
    }

    /**
     * The driver a collection would be attributed to, by name: whoever ran
     * the trip once it is completed, otherwise whoever is currently
     * assigned. Mirrors TransportationBooking::collectingDriverId(), which
     * is what the domain action actually uses.
     */
    private static function collectingDriverName(TransportationBooking $record): string
    {
        $driver = $record->completedDriver ?? $record->driver;

        return $driver === null
            ? __('admin.transportation.no_driver')
            : $driver->name;
    }

    /**
     * The customer-payment state as a badge: collected, not recorded, or —
     * the one the office needs to see — a completed trip whose cash has not
     * been accounted for.
     */
    public static function collectionStatusLabel(TransportationBooking $record): string
    {
        return match (true) {
            $record->hasRecordedCollection() => __('admin.transportation_finance.collection_recorded'),
            $record->status === TransportationBookingStatus::Completed => __('admin.transportation_finance.collection_awaiting'),
            default => __('admin.transportation_finance.collection_not_recorded'),
        };
    }

    public static function collectionStatusColor(TransportationBooking $record): string
    {
        return match (true) {
            $record->hasRecordedCollection() => 'success',
            $record->isAwaitingCollectionRecord() => 'danger',
            default => 'gray',
        };
    }

    /**
     * Runs a financial action as the signed-in administrator, turning its
     * refusal into a notification instead of an error page.
     *
     * The ability is re-checked here rather than relied upon from
     * `visible()`: a hidden button is a UI decision, and the domain action's
     * own check is the one that actually stands between a crafted request
     * and the ledger.
     *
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
