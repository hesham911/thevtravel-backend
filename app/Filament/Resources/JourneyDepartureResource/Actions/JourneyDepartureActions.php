<?php

namespace App\Filament\Resources\JourneyDepartureResource\Actions;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\ReassignBookingFromCancelledDeparture;
use App\Actions\Journeys\RemoveBookingFromDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

/**
 * The dashboard's buttons for an operational departure.
 *
 * One definition per action, shared by the table row and the detail page's
 * header, so the two can never drift into offering different rules.
 *
 * Each button carries two independent gates. `visible()` decides whether it
 * is worth showing — the administrator holds the permission AND the
 * departure is in a state where the move applies. The handler then calls the
 * domain action, which checks everything again and refuses on its own terms:
 * the button is a shortcut to the rule, never the rule itself, so a stale
 * page cannot drive a departure somewhere its rules forbid.
 *
 * The merge button is the one that matters. Before it commits, its modal
 * shows the projected head count, the vehicle the combined party will need
 * and what the estimated profit moves from and to — calculated by the same
 * service that will cost the departure afterwards. A merge that takes a
 * microbus to nine passengers and a minibus is exactly the decision an
 * operator should see priced before they make it, not after.
 *
 * Nothing here writes to a booking's price, discount or status. Merging is
 * operational.
 */
class JourneyDepartureActions
{
    /**
     * Put an eligible Group booking on this departure.
     *
     * The select offers only bookings that would actually pass: same
     * journey, same date, Group, not final, not already assigned, and
     * fitting in the largest vehicle. A list that offered impossible
     * choices and refused them afterwards would be a worse screen, and the
     * action re-checks every one of those rules regardless.
     */
    public static function assignBooking(): Action
    {
        return Action::make('assignBookingToDeparture')
            ->label(__('admin.journey_departures.action_assign'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->modalDescription(__('admin.journey_departures.action_assign_description'))
            ->schema(fn (JourneyDeparture $record): array => [
                Select::make('booking_id')
                    ->label(__('admin.journey_departures.field_booking'))
                    ->options(self::assignableBookingOptions($record))
                    ->searchable()
                    ->required()
                    ->live(),

                // The projection, before anything is written. Shows the
                // vehicle upgrade and its effect on profit while the
                // administrator can still decide against it.
                Placeholder::make('merge_projection')
                    ->hiddenLabel()
                    ->content(fn (Get $get): HtmlString => new HtmlString(
                        self::projectionSummary($record, $get('booking_id'))
                    ))
                    ->visible(fn (Get $get): bool => filled($get('booking_id'))),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('assign', $record)
                && $record->status->acceptsAssignmentChanges())
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                function (Admin $admin) use ($record, $data): void {
                    $booking = JourneyBooking::query()->findOrFail($data['booking_id']);

                    app(AssignBookingToDeparture::class)->handle($admin, $record, $booking);
                },
                __('admin.journey_departures.assigned'),
            ));
    }

    /**
     * Take a booking off this departure. Offered on the bookings relation
     * manager row rather than the header, because it acts on one booking.
     */
    public static function reassignBooking(): Action
    {
        return Action::make('reassignBookingFromCancelledDeparture')
            ->label(__('admin.journey_departures.action_reassign'))
            ->requiresConfirmation()
            ->visible(fn (JourneyBooking $record): bool => $record->departure?->status === JourneyDepartureStatus::Cancelled
                && ! $record->status->isFinal()
                && (bool) auth('admin')->user()?->can('assign', $record->departure))
            ->schema(fn (JourneyBooking $record): array => [
                Select::make('target_departure_id')
                    ->label(__('admin.journey_departures.replacement_departure'))
                    ->options(JourneyDeparture::query()->mergeableWith($record)
                        ->whereIn('status', ['planned', 'confirmed'])
                        ->orderBy('id')->pluck('reference', 'id'))
                    ->required()->searchable(),
            ])
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(ReassignBookingFromCancelledDeparture::class)->handle(
                    $admin, $record->departure, JourneyDeparture::findOrFail($data['target_departure_id']), $record,
                ),
                __('admin.journey_departures.reassigned'),
            ));
    }

    public static function removeBooking(): Action
    {
        return Action::make('removeBookingFromDeparture')
            ->label(__('admin.journey_departures.action_remove'))
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(__('admin.journey_departures.action_remove_description'))
            ->visible(function (JourneyBooking $record): bool {
                $departure = $record->departure;

                return $departure !== null
                    && (bool) auth('admin')->user()?->can('assign', $departure)
                    && $departure->status->acceptsAssignmentChanges();
            })
            ->action(fn (JourneyBooking $record) => self::run(
                function (Admin $admin) use ($record): void {
                    app(RemoveBookingFromDeparture::class)->handle($admin, $record->departure, $record);
                },
                __('admin.journey_departures.removed'),
            ));
    }

    /**
     * Record the vehicle actually going out.
     *
     * The private car is not offered: a shared departure never runs one.
     * A vehicle smaller than the party on board is refused by the action.
     */
    public static function changeVehicle(): Action
    {
        return Action::make('changeDepartureVehicle')
            ->label(__('admin.journey_departures.action_change_vehicle'))
            ->icon(Heroicon::OutlinedTruck)
            ->schema(fn (JourneyDeparture $record): array => [
                Placeholder::make('required_vehicle')
                    ->label(__('admin.journey_departures.field_vehicle_required'))
                    ->content(fn (): string => $record->requiredVehicle()?->label()
                        ?? __('admin.journey_departures.no_bookings_yet')),

                Select::make('vehicle_category')
                    ->label(__('admin.journey_departures.field_vehicle_category'))
                    ->helperText(__('admin.journey_departures.field_vehicle_helper'))
                    ->options(self::groupVehicleOptions())
                    ->default($record->vehicle_category?->value)
                    ->native(false)
                    ->nullable(),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('update', $record)
                && $record->status->acceptsAssignmentChanges())
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(UpdateJourneyDeparture::class)->setVehicle(
                    $admin,
                    $record,
                    filled($data['vehicle_category'] ?? null)
                        ? VehicleCategory::from($data['vehicle_category'])
                        : null,
                ),
                __('admin.journey_departures.vehicle_changed'),
            ));
    }

    /** Record what was actually paid, after the day. */
    public static function recordActualCosts(): Action
    {
        return Action::make('recordDepartureActualCosts')
            ->label(__('admin.journey_departures.action_record_actual_costs'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->modalDescription(__('admin.journey_departures.section_actual_costs_description'))
            ->schema(fn (JourneyDeparture $record): array => [
                TextInput::make('actual_egp_per_usd')
                    ->label(__('admin.journey_departures.actual_fx_rate'))
                    ->helperText(__('admin.journey_departures.actual_fx_helper'))
                    ->numeric()->minValue(0.0001)->maxValue(99999999.9999)->step('0.0001')->required()
                    ->default($record->actual_egp_per_usd)
                    ->readOnly($record->actual_egp_per_usd !== null),
                self::actualCostField('actual_vehicle_cost_egp', $record),
                self::actualCostField('actual_guide_cost_egp', $record),
                self::actualCostField('actual_permit_cost_egp', $record),
                self::actualCostField('actual_meal_cost_egp', $record),
                self::actualCostField('actual_extra_cost_egp', $record)->label(__('journey_setup.actual_extra_cost')),
                Textarea::make('actual_cost_notes')
                    ->label(__('admin.journey_departures.field_actual_cost_notes'))
                    ->default($record->actual_cost_notes)
                    ->rows(3)
                    ->maxLength(2000),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('update', $record))
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(UpdateJourneyDeparture::class)->recordActualCosts(
                    admin: $admin,
                    departure: $record,
                    vehicleCost: $data['actual_vehicle_cost_egp'] ?? null,
                    guideCost: $data['actual_guide_cost_egp'] ?? null,
                    permitCost: $data['actual_permit_cost_egp'] ?? null,
                    mealCost: $data['actual_meal_cost_egp'] ?? null,
                    notes: $data['actual_cost_notes'] ?? null,
                    extraCost: $data['actual_extra_cost_egp'] ?? null,
                    egpPerUsd: $data['actual_egp_per_usd'] ?? null,
                ),
                __('admin.journey_departures.actual_costs_recorded'),
            ));
    }

    public static function confirm(): Action
    {
        return self::statusAction(
            'confirmDeparture',
            JourneyDepartureStatus::Confirmed,
            __('admin.journey_departures.action_confirm'),
            Heroicon::OutlinedCheckCircle,
            'success',
        );
    }

    public static function complete(): Action
    {
        return self::statusAction(
            'completeDeparture',
            JourneyDepartureStatus::Completed,
            __('admin.journey_departures.action_complete'),
            Heroicon::OutlinedFlag,
            'gray',
        );
    }

    /**
     * Cancel the departure — the van, not the holidays.
     *
     * The bookings on it keep their prices and their own statuses. They are
     * retained until an administrator explicitly reassigns them. Cancelling
     * an individual booking remains a separate decision.
     */
    public static function cancel(): Action
    {
        return Action::make('cancelDeparture')
            ->label(__('admin.journey_departures.action_cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->schema([
                Textarea::make('reason')
                    ->label(__('admin.journey_departures.field_cancellation_reason'))
                    ->required()
                    ->rows(3)
                    ->maxLength(2000),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('update', $record)
                && $record->status->acceptsAssignmentChanges())
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(UpdateJourneyDeparture::class)->setStatus(
                    $admin,
                    $record,
                    JourneyDepartureStatus::Cancelled,
                    $data['reason'] ?? null,
                ),
                __('admin.journey_departures.status_changed'),
            ));
    }

    public static function clearReviewFlag(): Action
    {
        return Action::make('clearDepartureReviewFlag')
            ->label(__('admin.journey_departures.action_clear_review'))
            ->icon(Heroicon::OutlinedEyeSlash)
            ->requiresConfirmation()
            ->visible(fn (JourneyDeparture $record): bool => self::can('update', $record)
                && $record->needsReview())
            ->action(fn (JourneyDeparture $record) => self::run(
                fn (Admin $admin) => app(UpdateJourneyDeparture::class)->clearReviewFlag($admin, $record),
                __('admin.journey_departures.review_cleared'),
            ));
    }

    // ── Internals ────────────────────────────────────────────────────────

    private static function statusAction(
        string $name,
        JourneyDepartureStatus $status,
        string $label,
        Heroicon $icon,
        string $color,
    ): Action {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->visible(fn (JourneyDeparture $record): bool => self::can('update', $record)
                && $record->status->acceptsAssignmentChanges()
                && $record->status !== $status)
            ->action(fn (JourneyDeparture $record) => self::run(
                fn (Admin $admin) => app(UpdateJourneyDeparture::class)->setStatus($admin, $record, $status),
                __('admin.journey_departures.status_changed'),
            ));
    }

    private static function actualCostField(string $name, JourneyDeparture $record): TextInput
    {
        return TextInput::make($name)
            ->label(__('admin.journey_departures.field_'.$name))
            ->numeric()
            ->minValue(0)
            ->step('0.01')
            ->suffix(Egp::CURRENCY)
            // Pre-filled with what is stored, NOT with the estimate. A blank
            // line must stay blank: "nobody has entered this" and "this cost
            // nothing" are different facts.
            ->default(Egp::parse($record->{$name}))
            ->nullable();
    }

    /**
     * Group vehicles only. The private car is absent because a shared
     * departure never runs one, and offering it would invite a refusal.
     *
     * @return array<string, string>
     */
    private static function groupVehicleOptions(): array
    {
        $options = [];

        foreach ([VehicleCategory::Microbus, VehicleCategory::Minibus] as $vehicle) {
            $options[$vehicle->value] = $vehicle->label()
                .' ('.$vehicle->minCapacity().'–'.$vehicle->maxCapacity().')';
        }

        return $options;
    }

    /**
     * The bookings that could join this departure, labelled with what they
     * would add.
     *
     * @return array<int, string>
     */
    private static function assignableBookingOptions(JourneyDeparture $record): array
    {
        $remaining = $record->remainingCapacity();

        return JourneyBooking::query()
            ->where('journey_id', $record->journey_id)
            ->whereDate('travel_date', $record->departure_date->toDateString())
            ->where('booking_type', JourneyBookingType::Group->value)
            ->whereNull('journey_departure_id')
            ->whereNotIn('status', [
                JourneyBookingStatus::Cancelled->value,
                JourneyBookingStatus::Completed->value,
            ])
            ->orderBy('reference')
            ->get()
            ->filter(fn (JourneyBooking $booking): bool => $booking->total_travellers <= $remaining)
            ->mapWithKeys(fn (JourneyBooking $booking): array => [
                $booking->getKey() => $booking->reference
                    .' — '.$booking->customer_full_name
                    .' ('.$booking->total_travellers.')',
            ])
            ->all();
    }

    /**
     * The merge, priced, before it happens.
     *
     * Deliberately plain text rather than a table: it is one sentence an
     * operator reads and acts on. "Cannot be estimated" is said as such
     * rather than shown as a zero, because a zero cost looks like a
     * spectacular profit.
     */
    private static function projectionSummary(JourneyDeparture $departure, mixed $bookingId): string
    {
        if (! auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')) {
            return '';
        }

        $booking = JourneyBooking::query()->find($bookingId);

        if ($booking === null) {
            return '';
        }

        try {
            $projection = app(JourneyDepartureCosting::class)->projectWith($departure, $booking);
        } catch (JourneyBookingException|JourneyDepartureException $exception) {
            return e($exception->getMessage());
        }

        $notEstimable = __('admin.journey_departures.cost_not_estimable');

        $message = __(
            $projection['vehicle_changes']
                ? 'admin.journey_departures.vehicle_upgrade_notice'
                : 'admin.journey_departures.vehicle_unchanged_notice',
            [
                'from' => $projection['passengers_before'],
                'to' => $projection['passengers_after'],
                'vehicle' => $projection['vehicle_after']?->label() ?? '—',
                'current' => $projection['vehicle_before']?->label() ?? '—',
                'profit_before' => $projection['profit_before'] === null
                    ? $notEstimable
                    : Money::formatWithCurrency($projection['profit_before']),
                'profit_after' => $projection['profit_after'] === null
                    ? $notEstimable
                    : Money::formatWithCurrency($projection['profit_after']),
            ],
        );

        if ($projection['loss_after']) {
            $message .= ' '.__('admin.journey_departures.loss_warning');
        }

        return e($message);
    }

    private static function run(callable $handler, string $successMessage): void
    {
        $admin = auth('admin')->user();

        if (! $admin instanceof Admin) {
            return;
        }

        try {
            $handler($admin);
        } catch (JourneyDepartureException|JourneyBookingException|DomainException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($successMessage)->success()->send();
    }

    private static function can(string $ability, JourneyDeparture $record): bool
    {
        return (bool) auth('admin')->user()?->can($ability, $record);
    }
}
