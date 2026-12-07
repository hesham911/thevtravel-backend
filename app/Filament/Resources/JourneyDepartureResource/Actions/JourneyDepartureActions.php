<?php

namespace App\Filament\Resources\JourneyDepartureResource\Actions;

use App\Actions\Journeys\AssignBookingToDeparture;
use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ReassignBookingFromCancelledDeparture;
use App\Actions\Journeys\RecordDepartureExpense;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\RecordTransportationFeePayment;
use App\Actions\Journeys\RemoveBookingFromDeparture;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Enums\Journeys\ActualExpenseStatus;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\JourneyDepartureStatus;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyDepartureException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\JourneyDeparture;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyDepartureCosting;
use App\Services\Journeys\JourneyDepartureReconciliation;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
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

    /**
     * Record one real expense incurred on the day.
     *
     * One expense at a time, itemised, because the journey's budget is
     * itemised: the old modal had four fixed boxes — vehicle, permits,
     * meals, and a bucket called "extra" — so an operation with five real
     * expenses could name two of them and had to pile the rest into one
     * unexplained figure. The actual cost could then never be compared with
     * the budget it existed to test.
     *
     * There is no vehicle box any more, deliberately. The vehicle and the
     * driver are ONE agreed EGP fee on the departure, and a second place to
     * record the van is how the same money gets subtracted twice. The guide
     * fee is absent for the same reason.
     *
     * "What is known" is the field that matters. An expense left as not
     * established keeps the departure's realised cost unknown, which is the
     * honest answer; recording it as zero would show a profit the operation
     * has not made, and because that reads as good news nobody would
     * question it.
     */
    public static function recordExpense(): Action
    {
        return Action::make('recordDepartureExpense')
            ->label(__('admin.journey_departures.record_actual_expense'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->modalDescription(__('admin.journey_departures.section_actual_costs_description'))
            ->schema(fn (JourneyDeparture $record): array => [
                TextInput::make('egp_per_usd')
                    ->label(__('admin.journey_departures.actual_fx_rate'))
                    ->helperText(__('admin.journey_departures.actual_fx_helper'))
                    ->numeric()->minValue(0.0001)->maxValue(99999999.9999)->step('0.0001')->required()
                    ->default($record->reporting_egp_per_usd ?? $record->reportingRate())
                    // Immutable once the operation has reported at a rate:
                    // letting it move would rewrite a historical margin
                    // without anybody editing a figure.
                    ->readOnly($record->reporting_egp_per_usd !== null),
                Select::make('item_key')
                    ->label(__('admin.journey_departure_expenses.field_item'))
                    ->helperText(__('admin.journey_departure_expenses.field_item_hint'))
                    // The expenses this departure actually incurs and has
                    // no figure against yet — not the journey's whole
                    // configuration. An administrator picks from what is
                    // outstanding rather than retyping the budget, and the
                    // two agreed obligations are absent by construction:
                    // each is entered with the agreement that created it,
                    // and offering either here as well is the duplicate
                    // entry this correction removes.
                    ->options(fn (): array => app(JourneyDepartureReconciliation::class)->enterableItemOptions($record))
                    ->searchable()
                    ->nullable(),
                TextInput::make('label')
                    ->label(__('admin.journey_departure_expenses.field_label'))
                    ->maxLength(255)
                    // Optional only because a budgeted item supplies it. The
                    // action refuses a line with neither.
                    ->nullable(),
                Select::make('status')
                    ->label(__('admin.journey_departure_expenses.field_status'))
                    ->helperText(__('admin.journey_departure_expenses.status_hint'))
                    ->options(ActualExpenseStatus::options())
                    ->default(ActualExpenseStatus::Incurred->value)
                    ->live()
                    ->required(),
                TextInput::make('amount_egp')
                    ->label(__('admin.journey_departure_expenses.field_amount'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    ->suffix(Egp::CURRENCY)
                    // Shown and required only for an incurred line, so the
                    // form cannot produce the state the action refuses.
                    ->visible(fn (Get $get): bool => $get('status') === ActualExpenseStatus::Incurred->value)
                    ->required(fn (Get $get): bool => $get('status') === ActualExpenseStatus::Incurred->value),
                DatePicker::make('incurred_on')
                    ->label(__('admin.journey_departure_expenses.field_incurred_on'))
                    ->default($record->departure_date),
                Textarea::make('notes')
                    // The note belongs to this expense line, not to the
                    // departure: it explains this invoice.
                    ->label(__('admin.journey_departure_expenses.field_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('recordExpenses', $record)
                && $record->status !== JourneyDepartureStatus::Cancelled)
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(RecordDepartureExpense::class)->handle($record, $admin, $data),
                __('admin.journey_departures.actual_costs_recorded'),
            ));
    }

    /**
     * Record that the company paid the driver the agreed combined
     * transportation fee, in EGP.
     *
     * Available after completion on purpose: drivers are commonly settled
     * days later, and requiring a completed operation to be reopened to
     * record an ordinary payment would mean reopening a closed financial
     * record as routine.
     */
    public static function payTransportationFee(): Action
    {
        return Action::make('payTransportationFee')
            ->label(__('admin.journey_departures.pay_transportation_fee'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('warning')
            ->schema(fn (JourneyDeparture $record): array => [
                Placeholder::make('agreed')
                    ->label(__('admin.journey_departures.field_agreed_transportation_fee_egp'))
                    ->content(fn (): string => $record->agreed_transportation_fee_egp === null
                        ? '—'
                        : Egp::formatWithCurrency($record->agreed_transportation_fee_egp)),
                DateTimePicker::make('paid_at')
                    ->label(__('admin.journey_bookings.tour_guide_paid_at'))
                    ->seconds(false)
                    ->default(now()),
                TextInput::make('reference')
                    ->label(__('admin.journey_bookings.tour_guide_payment_reference'))
                    ->maxLength(255),
                Textarea::make('notes')
                    ->label(__('admin.journey_bookings.tour_guide_payment_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('payDriver', $record)
                && ($record->driver_id !== null || $record->completed_driver_id !== null)
                && $record->agreed_transportation_fee_egp !== null
                && ! $record->isTransportationFeePaid()
                && $record->status !== JourneyDepartureStatus::Cancelled)
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(RecordTransportationFeePayment::class)->handle($record, $admin, $data),
                __('admin.journey_departures.pay_transportation_fee'),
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

    /**
     * Declare that the departure ran. Not a plain status change: it freezes
     * who drove and what they earned, so it goes through its own action.
     */
    public static function complete(): Action
    {
        return Action::make('completeDeparture')
            ->label(__('admin.journey_departures.action_complete'))
            ->icon(Heroicon::OutlinedFlag)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('admin.journey_departures.complete_departure_hint'))
            ->visible(fn (JourneyDeparture $record): bool => self::can('complete', $record)
                && $record->status->acceptsAssignmentChanges())
            ->action(fn (JourneyDeparture $record) => self::run(
                fn (Admin $admin) => app(CompleteJourneyDeparture::class)->handle($admin, $record),
                __('admin.journey_departures.action_complete'),
            ));
    }

    /**
     * Put a driver on the departure and record the ONE combined EGP fee
     * agreed for it — the vehicle and the driver together.
     *
     * One fee for the operation, whatever number of bookings travel on it.
     * There is no percentage option: a share of revenue has no meaning on a
     * departure carrying several bookings. There is no separate vehicle cost
     * either, because the company does not make that agreement.
     */
    public static function assignDriver(): Action
    {
        return Action::make('assignJourneyDriver')
            ->label(__('admin.journey_departures.assign_driver'))
            ->icon(Heroicon::OutlinedTruck)
            ->color('info')
            ->fillForm(fn (JourneyDeparture $record): array => [
                'driver_id' => $record->driver_id,
                'fee_amount' => $record->agreed_transportation_fee_egp,
                'fee_notes' => $record->transportation_fee_notes,
            ])
            ->schema(fn (JourneyDeparture $record): array => [
                Select::make('driver_id')
                    ->label(__('admin.journey_departures.field_driver'))
                    ->options(self::driverOptions($record))
                    ->searchable()
                    ->required(),
                TextInput::make('fee_amount')
                    ->label(__('admin.journey_departures.field_agreed_transportation_fee_egp'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    // Pounds, because that is the currency the agreement is
                    // made in. The administrator enters the figure they
                    // agreed with the driver, not a conversion of it.
                    ->suffix(Egp::CURRENCY)
                    ->required()
                    ->helperText(__('admin.journey_departures.fees_once_hint')),
                Textarea::make('fee_notes')
                    ->label(__('admin.journey_departures.field_transportation_fee_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('assignDriver', $record)
                && $record->status->acceptsAssignmentChanges())
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(AssignJourneyDriver::class)->handle(
                    $record,
                    $admin,
                    Driver::query()->findOrFail($data['driver_id']),
                    $data,
                ),
                __('admin.journey_departures.assign_driver'),
            ));
    }

    /** Put a guide on the departure and record their lump sum for the day. */
    public static function assignTourGuide(): Action
    {
        return Action::make('assignTourGuide')
            ->label(__('admin.journey_departures.assign_tour_guide'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->color('info')
            ->fillForm(fn (JourneyDeparture $record): array => [
                'tour_guide_id' => $record->tour_guide_id,
                'fee_amount' => $record->agreed_guide_fee_egp,
                'agreement_notes' => $record->tour_guide_agreement_notes,
            ])
            ->schema(fn (JourneyDeparture $record): array => [
                Select::make('tour_guide_id')
                    ->label(__('admin.journey_departures.field_tour_guide'))
                    ->options(self::guideOptions($record))
                    ->searchable()
                    ->required(),
                TextInput::make('fee_amount')
                    ->label(__('admin.journey_departures.field_agreed_guide_fee_egp'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    ->suffix(Egp::CURRENCY)
                    ->required()
                    ->helperText(__('admin.journey_departures.fees_once_hint')),
                Textarea::make('agreement_notes')
                    ->label(__('admin.journey_departures.field_tour_guide_agreement_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            // Hidden where the journey has no guide service on this
            // departure: there is no obligation to create, and offering the
            // button would invite one.
            ->visible(fn (JourneyDeparture $record): bool => self::can('assignTourGuide', $record)
                && $record->requiresGuideService()
                && $record->status->acceptsAssignmentChanges()
                && ! $record->isTourGuidePaid())
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(AssignTourGuide::class)->handle(
                    $record,
                    $admin,
                    TourGuide::query()->findOrFail($data['tour_guide_id']),
                    $data,
                ),
                __('admin.journey_departures.assign_tour_guide'),
            ));
    }

    /** Record that the company paid the guide the agreed lump sum. */
    public static function payTourGuide(): Action
    {
        return Action::make('payTourGuide')
            ->label(__('admin.journey_departures.pay_tour_guide'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('warning')
            ->schema(fn (JourneyDeparture $record): array => [
                Placeholder::make('agreed')
                    ->label(__('admin.journey_departures.field_agreed_guide_fee_egp'))
                    ->content(fn (): string => $record->agreed_guide_fee_egp === null
                        ? '—'
                        : Egp::formatWithCurrency($record->agreed_guide_fee_egp)),
                DateTimePicker::make('paid_at')
                    ->label(__('admin.journey_bookings.tour_guide_paid_at'))
                    ->seconds(false)
                    ->default(now()),
                TextInput::make('reference')
                    ->label(__('admin.journey_bookings.tour_guide_payment_reference'))
                    ->maxLength(255),
                Textarea::make('notes')
                    ->label(__('admin.journey_bookings.tour_guide_payment_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('payTourGuide', $record)
                && $record->tour_guide_id !== null
                && ! $record->isTourGuidePaid()
                && $record->status !== JourneyDepartureStatus::Cancelled)
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(RecordTourGuidePayment::class)->handle($record, $admin, $data),
                __('admin.journey_departures.pay_tour_guide'),
            ));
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

    /**
     * Active drivers, plus whoever is already on this departure so a historic
     * assignment is still legible after a driver is deactivated.
     *
     * @return array<int, string>
     */
    private static function driverOptions(JourneyDeparture $record): array
    {
        return Driver::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('is_active', true)
                ->orWhere('id', $record->driver_id))
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Driver $driver): array => [
                $driver->getKey() => $driver->name.' — '.$driver->vehicle_summary,
            ])
            ->all();
    }

    /**
     * Active guides, each labelled with the languages they work in and
     * whether they are already out on another departure that day — shown as
     * help rather than enforced, because a guide's own day is theirs to
     * arrange and the office may know something this table does not.
     *
     * @return array<int, string>
     */
    private static function guideOptions(JourneyDeparture $record): array
    {
        $date = $record->departure_date->toDateString();

        return TourGuide::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('is_active', true)
                ->orWhere('id', $record->tour_guide_id))
            ->withCount(['journeyDepartures as same_day_count' => fn (Builder $query) => $query
                ->whereDate('departure_date', $date)
                ->where('status', '!=', JourneyDepartureStatus::Cancelled->value)
                ->where('id', '!=', $record->getKey())])
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (TourGuide $guide): array => [
                $guide->getKey() => trim(sprintf(
                    '%s%s%s',
                    $guide->name,
                    $guide->languages_summary === '' ? '' : ' — '.$guide->languages_summary,
                    $guide->same_day_count > 0 ? ' — ⚠ '.$guide->same_day_count : '',
                )),
            ])
            ->all();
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

        $message = __(
            $projection['vehicle_changes']
                ? 'admin.journey_departures.vehicle_upgrade_notice'
                : 'admin.journey_departures.vehicle_unchanged_notice',
            [
                'from' => $projection['passengers_before'],
                'to' => $projection['passengers_after'],
                'vehicle' => $projection['vehicle_after']?->label() ?? '—',
                'current' => $projection['vehicle_before']?->label() ?? '—',
            ],
        );

        // The profit is a second sentence, not a clause of the first.
        //
        // Both figures used to be interpolated into the sentence above, and
        // a profit that cannot be estimated is not a figure — it is an
        // explanation ending in a full stop. Dropped into ":profit_before"
        // it produced "Estimated profit moves from Cannot be estimated: the
        // journey is missing operating costs for this party size, or no
        // exchange rate is configured. to $120.00." — unreadable at exactly
        // the moment the projection is worth reading.
        //
        // So each of the four cases gets its own sentence: the move when both
        // figures are known, the one figure that is known when only one is,
        // and the reason alone when neither is. A figure that exists is never
        // withheld because its counterpart is missing, and no zero ever
        // stands in for an unknown amount — a zero cost reads as a
        // spectacular profit.
        $message .= ' '.self::profitSentence($projection);

        if ($projection['loss_after']) {
            $message .= ' '.__('admin.journey_departures.loss_warning');
        }

        return e($message);
    }

    /**
     * The profit clause of the merge projection.
     *
     * @param  array{profit_before: ?string, profit_after: ?string}  $projection
     */
    private static function profitSentence(array $projection): string
    {
        $before = $projection['profit_before'];
        $after = $projection['profit_after'];
        $reason = __('admin.journey_departures.cost_not_estimable_reason');

        if ($before !== null && $after !== null) {
            return __('admin.journey_departures.profit_projection', [
                'profit_before' => Money::formatWithCurrency($before),
                'profit_after' => Money::formatWithCurrency($after),
            ]);
        }

        if ($after !== null) {
            return __('admin.journey_departures.profit_projection_after_only', [
                'profit_after' => Money::formatWithCurrency($after),
                'reason' => $reason,
            ]);
        }

        if ($before !== null) {
            return __('admin.journey_departures.profit_projection_before_only', [
                'profit_before' => Money::formatWithCurrency($before),
                'reason' => $reason,
            ]);
        }

        return __('admin.journey_departures.profit_projection_unavailable', ['reason' => $reason]);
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
