<?php

namespace App\Filament\Resources\TransportationBookingResource\Actions;

use App\Actions\Transportation\AssignDriverToBooking;
use App\Actions\Transportation\CancelTransportationBooking;
use App\Actions\Transportation\CompleteTransportationBooking;
use App\Actions\Transportation\ConfirmTransportationBooking;
use App\Actions\Transportation\MoveTransportationBookingIntoReview;
use App\Actions\Transportation\UpdateTransportationBookingAdminNotes;
use App\Enums\Transportation\TransportationBookingStatus;
use App\Exceptions\Transportation\TransportationBookingException;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\TransportationBooking;
use App\Support\Transportation\DriverSchedulingContext;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * The dashboard's lifecycle buttons for a transportation booking.
 *
 * One definition per action, shared by the table row and the detail page's
 * header, so the two can never drift into offering different rules.
 *
 * Each button carries two independent gates. `visible()` decides whether it
 * is worth showing — the administrator holds the permission AND the booking
 * is in a state where the move is legal. The handler then calls the domain
 * action, which checks the transition again and refuses on its own terms:
 * the button is a shortcut to the rule, never the rule itself, so a stale
 * page or a hand-made Livewire request cannot drive a booking somewhere its
 * own lifecycle forbids.
 *
 * Nothing here writes to the model directly. Everything goes through
 * App\Actions\Transportation, which is also what writes the assignment
 * history and the activity trail.
 */
class TransportationBookingActions
{
    public static function review(): Action
    {
        return Action::make('review')
            ->label(__('admin.transportation.action_review'))
            ->icon(Heroicon::OutlinedEye)
            ->color('info')
            ->modalDescription(__('admin.transportation.action_review_description'))
            ->requiresConfirmation()
            ->visible(fn (TransportationBooking $record): bool => self::can('review', $record)
                && $record->status->canTransitionTo(TransportationBookingStatus::InReview))
            ->action(function (TransportationBooking $record): void {
                self::run(
                    $record,
                    'review',
                    fn (Admin $admin) => app(MoveTransportationBookingIntoReview::class)->handle($record, $admin),
                    __('admin.transportation.notification_in_review'),
                );
            });
    }

    public static function confirm(): Action
    {
        return Action::make('confirm')
            ->label(__('admin.transportation.action_confirm'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->modalDescription(__('admin.transportation.action_confirm_description'))
            ->fillForm(fn (TransportationBooking $record): array => [
                'price_usd' => $record->confirmed_price_usd,
                'pickup_at' => $record->pickup_at,
                'return_at' => $record->return_at,
                'admin_notes' => $record->admin_notes,
            ])
            ->schema(fn (TransportationBooking $record): array => [
                TextInput::make('price_usd')
                    ->label(__('admin.transportation.field_confirmed_price_usd'))
                    // Typed, never calculated: the number is whatever was
                    // agreed with the customer. The hint is there so nobody
                    // reads a confirmed price as money already received.
                    ->helperText(__('admin.transportation.price_not_collected_hint'))
                    ->numeric()
                    ->prefix('$')
                    ->required()
                    ->minValue(0.01)
                    ->maxValue(99999999.99),
                DateTimePicker::make('pickup_at')
                    ->label(__('admin.transportation.field_pickup_at'))
                    ->seconds(false)
                    ->required(),
                DateTimePicker::make('return_at')
                    ->label(__('admin.transportation.field_return_at'))
                    ->seconds(false)
                    ->after('pickup_at')
                    ->visible($record->isReturnTrip())
                    ->required($record->isReturnTrip()),
                Textarea::make('admin_notes')
                    ->label(__('admin.transportation.field_admin_notes'))
                    ->rows(3)
                    ->maxLength(2000),
            ])
            ->visible(fn (TransportationBooking $record): bool => self::can('confirm', $record)
                && $record->status->canTransitionTo(TransportationBookingStatus::Confirmed))
            ->action(function (TransportationBooking $record, array $data): void {
                self::run(
                    $record,
                    'confirm',
                    fn (Admin $admin) => app(ConfirmTransportationBooking::class)->handle($record, $admin, $data),
                    __('admin.transportation.notification_confirmed'),
                );
            });
    }

    public static function assignDriver(): Action
    {
        return Action::make('assignDriver')
            ->label(fn (TransportationBooking $record): string => $record->driver_id === null
                ? __('admin.transportation.action_assign_driver')
                : __('admin.transportation.action_reassign_driver'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('primary')
            ->modalDescription(__('admin.transportation.action_assign_driver_description'))
            ->fillForm(fn (TransportationBooking $record): array => [
                'driver_id' => $record->driver_id,
            ])
            ->schema(fn (TransportationBooking $record): array => [
                Select::make('driver_id')
                    ->label(__('admin.transportation.field_driver'))
                    // Only active drivers are offered, and an inactive one is
                    // refused by the domain action as well. The option label
                    // carries the seat count because capacity is the thing a
                    // dispatcher checks before anything else.
                    ->options(fn (): array => self::driverOptions($record))
                    ->searchable()
                    ->required()
                    ->live(),

                // Advisory, never blocking: what else this driver is doing
                // near the requested time, and whether the car is big enough.
                Placeholder::make('scheduling_context')
                    ->label(__('admin.transportation.scheduling_heading'))
                    ->content(fn (Get $get): HtmlString => self::schedulingContext($record, $get('driver_id'))),
            ])
            ->visible(fn (TransportationBooking $record): bool => self::can('assignDriver', $record)
                && ! $record->isFinalised())
            ->action(function (TransportationBooking $record, array $data): void {
                $driver = filled($data['driver_id'] ?? null)
                    ? Driver::withTrashed()->find($data['driver_id'])
                    : null;

                self::run(
                    $record,
                    'assignDriver',
                    fn (Admin $admin) => app(AssignDriverToBooking::class)->handle($record, $driver, $admin),
                    $driver === null
                        ? __('admin.transportation.notification_unassigned')
                        : __('admin.transportation.notification_assigned'),
                );
            });
    }

    public static function complete(): Action
    {
        return Action::make('complete')
            ->label(__('admin.transportation.action_complete'))
            ->icon(Heroicon::OutlinedFlag)
            ->color('success')
            ->modalDescription(__('admin.transportation.action_complete_description'))
            ->requiresConfirmation()
            ->visible(fn (TransportationBooking $record): bool => self::can('complete', $record)
                && $record->status->canTransitionTo(TransportationBookingStatus::Completed))
            ->action(function (TransportationBooking $record): void {
                self::run(
                    $record,
                    'complete',
                    fn (Admin $admin) => app(CompleteTransportationBooking::class)->handle($record, $admin),
                    __('admin.transportation.notification_completed'),
                );
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancel')
            ->label(__('admin.transportation.action_cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->modalDescription(__('admin.transportation.action_cancel_description'))
            ->schema([
                Textarea::make('cancellation_reason')
                    ->label(__('admin.transportation.field_cancellation_reason'))
                    ->rows(3)
                    ->required()
                    ->maxLength(1000),
            ])
            ->visible(fn (TransportationBooking $record): bool => self::can('cancel', $record)
                && $record->status->canTransitionTo(TransportationBookingStatus::Cancelled))
            ->action(function (TransportationBooking $record, array $data): void {
                self::run(
                    $record,
                    'cancel',
                    fn (Admin $admin) => app(CancelTransportationBooking::class)->handle(
                        $record,
                        $admin,
                        $data['cancellation_reason'],
                    ),
                    __('admin.transportation.notification_cancelled'),
                );
            });
    }

    /**
     * The internal note, editable at any point including after the trip is
     * settled: what becomes read-only on a completed booking is its
     * operational detail, not the team's commentary on it.
     */
    public static function editNotes(): Action
    {
        return Action::make('editNotes')
            ->label(__('admin.transportation.action_edit_notes'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->fillForm(fn (TransportationBooking $record): array => [
                'admin_notes' => $record->admin_notes,
            ])
            ->schema([
                Textarea::make('admin_notes')
                    ->label(__('admin.transportation.field_admin_notes'))
                    ->rows(4)
                    ->maxLength(2000),
            ])
            ->visible(fn (TransportationBooking $record): bool => self::can('update', $record))
            ->action(function (TransportationBooking $record, array $data): void {
                self::run(
                    $record,
                    'update',
                    fn (Admin $admin) => app(UpdateTransportationBookingAdminNotes::class)->handle(
                        $record,
                        $admin,
                        $data['admin_notes'] ?? null,
                    ),
                    __('admin.transportation.notification_notes_updated'),
                );
            });
    }

    /**
     * Click-to-chat with the customer on their normalized number. A link,
     * not a handler: nothing is sent from here and nothing is recorded,
     * because the conversation happens in WhatsApp.
     */
    public static function whatsapp(): Action
    {
        return Action::make('whatsapp')
            ->label(__('admin.transportation.action_whatsapp'))
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('gray')
            ->url(fn (TransportationBooking $record): string => $record->whatsapp_url)
            ->openUrlInNewTab()
            ->visible(fn (TransportationBooking $record): bool => self::can('view', $record)
                && filled($record->customer_phone_e164));
    }

    /**
     * Runs a domain action as the signed-in administrator, turning its
     * refusal into a notification instead of an error page.
     *
     * The ability is re-checked here rather than relied upon from
     * `visible()`: a hidden button is a UI decision, and only this check
     * stands between a crafted request and the transition.
     *
     * @param  callable(Admin): mixed  $handler
     */
    private static function run(
        TransportationBooking $record,
        string $ability,
        callable $handler,
        string $successMessage,
    ): void {
        $admin = auth('admin')->user();

        if ($admin === null || ! $admin->can($ability, $record)) {
            Notification::make()
                ->title(__('admin.transportation.notification_unauthorized'))
                ->danger()
                ->send();

            return;
        }

        try {
            $handler($admin);
        } catch (TransportationBookingException|TransportationFinanceException $exception) {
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

    private static function can(string $ability, TransportationBooking $record): bool
    {
        return (bool) auth('admin')->user()?->can($ability, $record);
    }

    /**
     * Active drivers, labelled with the seat count the dispatcher is about to
     * compare against this booking's party. A driver already on the booking
     * is kept in the list even if they have since been deactivated, so the
     * select can still show the current assignment.
     *
     * @return array<int, string>
     */
    private static function driverOptions(TransportationBooking $record): array
    {
        return Driver::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('is_active', true)
                ->orWhere('id', $record->driver_id))
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Driver $driver): array => [
                $driver->getKey() => sprintf(
                    '%s — %s — %s',
                    $driver->name,
                    __('admin.transportation.scheduling_capacity', [
                        'capacity' => $driver->passenger_capacity,
                        'passengers' => $record->total_passengers,
                    ]),
                    $driver->vehicle_summary,
                ),
            ])
            ->all();
    }

    /**
     * The driver's nearby trips and any capacity or overlap warnings, as the
     * lines shown under the select.
     */
    private static function schedulingContext(TransportationBooking $record, mixed $driverId): HtmlString
    {
        if (blank($driverId)) {
            return new HtmlString(e(__('admin.transportation.scheduling_no_driver')));
        }

        $driver = Driver::withTrashed()->find($driverId);

        if ($driver === null) {
            return new HtmlString(e(__('admin.transportation.scheduling_no_driver')));
        }

        $context = DriverSchedulingContext::for($driver, $record);
        $lines = [];

        foreach ($context->warnings() as $warning) {
            $lines[] = '<strong>⚠ '.e($warning).'</strong>';
        }

        if ($context->nearbyBookings->isEmpty()) {
            $lines[] = e(__('admin.transportation.scheduling_none'));
        }

        foreach ($context->nearbyBookings as $nearby) {
            $lines[] = e(__('admin.transportation.scheduling_entry', [
                'reference' => $nearby->reference,
                'pickup' => $nearby->pickup_at->format('Y-m-d H:i'),
                'route' => $nearby->pickup_location.' → '.$nearby->dropoff_location,
            ]));
        }

        return new HtmlString(implode('<br>', $lines));
    }
}
