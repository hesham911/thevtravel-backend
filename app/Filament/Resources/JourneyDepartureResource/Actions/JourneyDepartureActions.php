<?php

namespace App\Filament\Resources\JourneyDepartureResource\Actions;

use App\Actions\Journeys\AssignBookingsToDeparture;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ReassignBookingFromCancelledDeparture;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\RecordTransportationFeePayment;
use App\Actions\Journeys\RemoveBookingFromDeparture;
use App\Actions\Journeys\SaveDepartureOperationalCosts;
use App\Actions\Journeys\UpdateJourneyDeparture;
use App\Enums\Journeys\ActualExpenseStatus;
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
use App\Services\Journeys\JourneyDepartureWorkspace;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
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
     * Put the eligible bookings on this departure — as many as apply, chosen
     * together.
     *
     * One selection, one projection, one write. Merging four parties used to
     * be four open-select-submit cycles with no way to see the combined party
     * until it was already committed; the capacity the fourth one would
     * exceed was discovered after the first three had been saved.
     *
     * The list offers only bookings that could actually join: same journey,
     * same date, a recorded type, not final, not already assigned, and
     * fitting in what is left of the largest vehicle. Private bookings are
     * offered too — a private booking is an exclusive vehicle and gets a
     * departure of its own, which is the commonest operation there is, and a
     * list restricted to Group bookings left no way to put one on a van at
     * all. Sharing against an exclusive agreement still asks for the written
     * authorization the assignment rules demand, in either direction.
     *
     * The projection prices the whole set before it commits: the combined
     * party, the vehicle it needs, the seats, and what it does to the
     * estimated profit. Every rule is enforced again by the domain action for
     * each booking inside one transaction, so a set containing one impossible
     * choice applies none of it.
     */
    public static function assignBookings(): Action
    {
        return Action::make('assignBookingsToDeparture')
            ->label(__('admin.journey_departures.action_assign'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(__('admin.journey_departures.action_assign_description'))
            ->modalSubmitActionLabel(__('admin.journey_departures.action_assign_submit'))
            ->schema(fn (JourneyDeparture $record): array => [
                CheckboxList::make('booking_ids')
                    ->label(__('admin.journey_departures.field_bookings'))
                    ->helperText(__('admin.journey_departures.field_bookings_helper'))
                    ->options(self::assignableBookingOptions($record))
                    ->descriptions(self::assignableBookingDescriptions($record))
                    ->searchable()
                    ->bulkToggleable()
                    ->required()
                    ->columns(1)
                    // On blur rather than on every keystroke: the projection
                    // below costs an estimate assembly, and a checkbox list
                    // commits its change the moment it is clicked anyway.
                    ->live(),

                // The whole set, priced, before anything is written.
                Placeholder::make('merge_projection')
                    ->label(__('admin.journey_departures.selection_heading'))
                    ->content(fn (Get $get): HtmlString => new HtmlString(
                        self::projectionSummary($record, (array) $get('booking_ids'))
                    ))
                    ->visible(fn (Get $get): bool => filled($get('booking_ids'))),

                // Asked only where exclusivity is actually at stake, and
                // required there. A private customer bought a vehicle to
                // themselves: sharing it, or putting them on somebody
                // else's, is a decision somebody has to put their name to.
                Textarea::make('authorization_note')
                    ->label(__('admin.journey_departures.field_sharing_authorization'))
                    ->helperText(__('admin.journey_departures.field_sharing_authorization_helper'))
                    ->rows(2)
                    ->maxLength(1000)
                    ->visible(fn (Get $get): bool => self::sharingNeedsAuthorization($record, (array) $get('booking_ids')))
                    ->required(fn (Get $get): bool => self::sharingNeedsAuthorization($record, (array) $get('booking_ids'))),
            ])
            ->visible(fn (JourneyDeparture $record): bool => self::can('assign', $record)
                && $record->status->acceptsAssignmentChanges())
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(AssignBookingsToDeparture::class)->handle(
                    $admin,
                    $record,
                    array_values((array) ($data['booking_ids'] ?? [])),
                    ['authorization_note' => $data['authorization_note'] ?? null],
                ),
                // What actually went on the van, named. A set of three that
                // reports "Booking assigned to the departure" leaves an
                // administrator to go and look.
                fn (array $result): string => __('admin.journey_departures.assigned_set', [
                    'count' => count($result['references']),
                    'travellers' => $result['travellers'],
                    'references' => implode(', ', $result['references']),
                ]),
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
     * The day's costs — all of them — in one form.
     *
     * This is the primary workflow of the departure workspace and it
     * replaces the one that was unusable. Recording what a morning cost used
     * to be one modal per expense: open, pick the item from a select, type a
     * figure, submit, and again for the next one, each cycle with its own
     * exchange-rate box. Five real expenses were five cycles, and the
     * administrator could not see the list they were working through while
     * they worked through it.
     *
     * Now the form IS the list. Every expense this departure incurs is
     * already on it, in the order the reconciliation assembles them, with
     * whatever has been recorded so far filled in — so nobody retypes the
     * budget, and nobody has to remember what was outstanding. One submit
     * writes the lot.
     *
     * Three authoritative records, not one
     * ------------------------------------
     * The form is a form. The records behind it are exactly the ones that
     * owned these amounts before:
     *
     *   the transportation fee  AssignJourneyDriver — ONE combined EGP amount
     *                           for the vehicle and the driver together, and
     *                           there is deliberately no second field for
     *                           either of them
     *   the guide's fee         AssignTourGuide, and only where the journey's
     *                           configuration says a guide applies to this
     *                           departure
     *   everything else         RecordDepartureExpense, one row per item
     *
     * Each section appears only for an administrator who holds that
     * operation's own permission, and SaveDepartureOperationalCosts checks
     * each one again on the way in: a unified form must not become a single
     * broad authority.
     *
     * Unanswered stays unanswered
     * ---------------------------
     * A row left on "not answered yet" writes nothing at all, so its line
     * stays in the state *not entered* and the departure's realised cost
     * stays incomplete. That is the point of the four other answers being
     * there — not established yet, a real figure, confirmed nothing,
     * confirmed not incurred — and the reason an empty box is never read as
     * a zero. A zero reads as good news, and nobody questions good news.
     */
    public static function recordCosts(): Action
    {
        return Action::make('recordDepartureCosts')
            ->label(__('admin.journey_departures.action_record_costs'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->modalWidth(Width::FiveExtraLarge)
            ->modalDescription(__('admin.journey_departures.cost_sheet_description'))
            ->modalSubmitActionLabel(__('admin.journey_departures.cost_sheet_submit'))
            ->fillForm(fn (JourneyDeparture $record): array => self::costSheetState($record))
            ->schema(fn (JourneyDeparture $record): array => self::costSheetSchema($record))
            ->visible(fn (JourneyDeparture $record): bool => $record->status !== JourneyDepartureStatus::Cancelled
                && (self::can('recordExpenses', $record)
                    || self::canAgreeTransportation($record)
                    || self::canAgreeGuide($record)))
            ->action(fn (JourneyDeparture $record, array $data) => self::run(
                fn (Admin $admin) => app(SaveDepartureOperationalCosts::class)->handle(
                    $record,
                    $admin,
                    self::costSheetPayload($record, $data),
                ),
                // Including what was NOT saved: a line left unanswered is
                // the state the sheet exists to keep honest, and an
                // administrator who meant to answer it should be told.
                fn (array $result): string => __('admin.journey_departures.actual_costs_recorded_summary', [
                    'expenses' => $result['expenses'],
                    'agreements' => $result['agreements'],
                    'unanswered' => $result['unanswered'],
                ]),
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
        return self::workspace()->assignableDrivers($record)
            ->mapWithKeys(fn (Driver $driver): array => [
                $driver->getKey() => trim(sprintf(
                    '%s — %s%s',
                    $driver->name,
                    $driver->vehicle_summary,
                    // Already out that day. Said where the choice is made,
                    // the way a guide's day is said, rather than only on the
                    // page afterwards.
                    $driver->same_day_count > 0 ? ' — ⚠ '.$driver->same_day_count : '',
                )),
            ])
            ->all();
    }

    /**
     * How the vehicle of the driver chosen IN THE FORM sits against the
     * party on board, as a sentence — or null when there is nothing to say.
     *
     * Advisory, like the same-day note beside it. A larger vehicle reads as
     * a plain statement of fact; only a party that does not fit is phrased
     * as a warning, and even that refuses nothing.
     */
    private static function driverFitMessage(JourneyDeparture $record, mixed $driverId): ?string
    {
        if (blank($driverId)) {
            return null;
        }

        $driver = self::workspace()->assignableDrivers($record)->firstWhere('id', (int) $driverId);
        $fit = self::workspace()->driverVehicleFit($record, $driver);

        if ($fit === null || $driver === null) {
            return null;
        }

        $needed = $record->operationalVehicle();

        return __('admin.journey_departures.driver_vehicle_'.$fit->value, [
            'capacity' => (int) $driver->passenger_capacity,
            'passengers' => $record->passengerCount(),
            'vehicle' => $needed?->label() ?? '—',
        ]);
    }

    /**
     * How many other departures the driver chosen IN THE FORM is already out
     * on that day — not the one already saved on the record.
     *
     * The warning has to answer the choice being made. Reading the saved
     * driver meant an administrator picking a driver who is already out saw
     * nothing at all until after they had saved it.
     */
    private static function driverConflicts(JourneyDeparture $record, mixed $driverId): int
    {
        if (blank($driverId)) {
            return 0;
        }

        return (int) (self::workspace()->assignableDrivers($record)
            ->firstWhere('id', (int) $driverId)?->same_day_count ?? 0);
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
     * The bookings that could join this departure, named as a person reads
     * them.
     *
     * @return array<int, string>
     */
    private static function assignableBookingOptions(JourneyDeparture $record): array
    {
        return self::workspace()->assignableBookings($record)
            ->mapWithKeys(fn (JourneyBooking $booking): array => [
                $booking->getKey() => $booking->reference.' — '.$booking->customer_full_name,
            ])
            ->all();
    }

    /**
     * What each one would bring: its type, its party and where its agreement
     * stands. The audit's complaint was that a planner had to know the
     * references already; this is the answer to that.
     *
     * @return array<int, string>
     */
    private static function assignableBookingDescriptions(JourneyDeparture $record): array
    {
        return self::workspace()->assignableBookings($record)
            ->mapWithKeys(fn (JourneyBooking $booking): array => [
                $booking->getKey() => implode(' · ', array_filter([
                    $booking->booking_type?->label(),
                    __('admin.journey_departures.travellers_count', ['count' => $booking->total_travellers]),
                    $booking->status->label(),
                ])),
            ])
            ->all();
    }

    /**
     * The bookings the administrator has actually ticked, in the order the
     * list offered them.
     *
     * @param  array<array-key, mixed>  $bookingIds
     * @return Collection<int, JourneyBooking>
     */
    private static function selectedBookings(JourneyDeparture $record, array $bookingIds): Collection
    {
        $ids = array_map('intval', array_filter($bookingIds, fn (mixed $id): bool => filled($id)));

        return self::workspace()->assignableBookings($record)
            ->filter(fn (JourneyBooking $booking): bool => in_array((int) $booking->getKey(), $ids, true))
            ->values();
    }

    /**
     * Whether this selection puts somebody on a vehicle that was sold as
     * exclusive, in either direction.
     *
     * A private booking alone on an empty departure is not sharing — it is
     * the ordinary standalone operation, and asking it to justify itself
     * would make the commonest case the awkward one.
     *
     * @param  array<array-key, mixed>  $bookingIds
     */
    private static function sharingNeedsAuthorization(JourneyDeparture $record, array $bookingIds): bool
    {
        $selected = self::selectedBookings($record, $bookingIds);

        if ($selected->isEmpty()) {
            return false;
        }

        $onBoard = $record->eligibleBookings();

        $exclusive = $selected->contains(
            fn (JourneyBooking $booking): bool => $booking->booking_type === JourneyBookingType::Private
        ) || $onBoard->contains(
            fn (JourneyBooking $booking): bool => $booking->booking_type === JourneyBookingType::Private
        );

        return $exclusive && ($onBoard->count() + $selected->count()) > 1;
    }

    /**
     * The merge, priced, before it happens — for the whole selection.
     *
     * Two sentences for everybody and a third for whoever may read money.
     * The party, the vehicle and the seats are operational facts a
     * dispatcher needs; the profit is behind the financial permission, and a
     * profit that cannot be estimated is said in words rather than shown as
     * a zero, because a zero cost reads as a spectacular margin.
     *
     * @param  array<array-key, mixed>  $bookingIds
     */
    private static function projectionSummary(JourneyDeparture $departure, array $bookingIds): string
    {
        $bookings = self::selectedBookings($departure, $bookingIds);

        if ($bookings->isEmpty()) {
            return '';
        }

        $travellers = (int) $bookings->sum(fn (JourneyBooking $booking): int => $booking->total_travellers);
        $before = $departure->passengerCount();
        $after = $before + $travellers;
        $largest = VehicleCategory::Minibus->maxCapacity();

        $message = __('admin.journey_departures.selection_party', [
            'bookings' => $bookings->count(),
            'travellers' => $travellers,
            'from' => $before,
            'to' => $after,
        ]);

        // Said here as well as refused by the action: the administrator can
        // still untick one while the modal is open.
        if ($after > $largest) {
            return e($message.' '.__('admin.journey_departures.error_capacity_exceeded', [
                'combined' => $after,
                'capacity' => $largest,
            ]));
        }

        $message .= ' '.self::vehicleSentence($departure, $after, $bookings);

        if (! auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')) {
            return e($message);
        }

        try {
            $projection = app(JourneyDepartureCosting::class)->projectWithAll($departure, $bookings);
        } catch (JourneyBookingException|JourneyDepartureException $exception) {
            return e($message.' '.$exception->getMessage());
        }

        $message .= ' '.self::profitSentence($projection, $before === 0);

        if ($projection['loss_after']) {
            $message .= ' '.__('admin.journey_departures.loss_warning');
        }

        return e($message);
    }

    /**
     * The vehicle the departure will need once the selection is on it —
     * derived the same way the departure derives it afterwards.
     *
     * One private booking travelling alone keeps the vehicle it bought:
     * sizing the projection by group size alone told an administrator that a
     * private couple would travel in a microbus, and then the record said
     * private car. A projection that disagrees with the result it is
     * projecting is worse than no projection.
     */
    private static function neededVehicle(JourneyDeparture $departure, int $passengers, Collection $selected): VehicleCategory
    {
        $onBoard = $departure->eligibleBookings();
        $exclusivePrivate = $onBoard->count() + $selected->count() === 1
            && ($onBoard->first() ?? $selected->first())?->booking_type === JourneyBookingType::Private;

        return $exclusivePrivate && VehicleCategory::PrivateCar->seats($passengers)
            ? VehicleCategory::PrivateCar
            : VehicleCategory::forGroupSize($passengers);
    }

    /**
     * The vehicle the combined party needs, and what that means for the one
     * already recorded.
     */
    private static function vehicleSentence(JourneyDeparture $departure, int $passengers, Collection $selected): string
    {
        $needed = self::neededVehicle($departure, $passengers, $selected);
        $recorded = $departure->vehicle_category;
        $current = $departure->operationalVehicle();

        $sentence = $current === null || $current === $needed
            ? __('admin.journey_departures.selection_vehicle_same', [
                'vehicle' => $needed->label(),
                'capacity' => $needed->maxCapacity(),
            ])
            : __('admin.journey_departures.selection_vehicle_change', [
                'vehicle' => $needed->label(),
                'current' => $current->label(),
                'capacity' => $needed->maxCapacity(),
            ]);

        // An explicitly recorded vehicle is the administrator's decision and
        // is never silently changed, so a party that outgrows it is said
        // plainly instead.
        if ($recorded !== null && $passengers > $recorded->maxCapacity()) {
            $sentence .= ' '.__('admin.journey_departures.vehicle_undersized_warning', [
                'capacity' => $recorded->maxCapacity(),
                'passengers' => $passengers,
            ]);
        }

        return $sentence;
    }

    /**
     * The profit clause of the merge projection.
     *
     * @param  array{profit_before: ?string, profit_after: ?string}  $projection
     */
    private static function profitSentence(array $projection, bool $departureIsEmpty = false): string
    {
        $before = $projection['profit_before'];
        $after = $projection['profit_after'];
        $reason = __('admin.journey_departures.cost_not_estimable_reason');

        // Nobody is on board yet, so there is no profit "as the departure
        // stands" to be unable to estimate. Saying that it cannot be
        // estimated because the journey is missing a cost names a
        // configuration problem that does not exist.
        if ($departureIsEmpty && $after !== null) {
            return __('admin.journey_departures.profit_projection_first', [
                'profit_after' => Money::formatWithCurrency($after),
            ]);
        }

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

    // ── The cost sheet ───────────────────────────────────────────────────

    /**
     * The form as it opens: every applicable expense, with whatever is
     * already recorded against it, and the two agreed obligations as they
     * stand.
     *
     * @return array<string, mixed>
     */
    private static function costSheetState(JourneyDeparture $record): array
    {
        $expenses = [];

        // A list, in the reconciliation's own order. The row's identity is
        // deliberately NOT carried in the submitted data: Filament re-keys a
        // repeater's items as it hydrates them, and an identity that
        // survives a round trip through the browser is an identity the
        // browser can change. The order does survive, so the saved rows are
        // matched back against this same assembly by position.
        foreach (self::workspace()->costSheetRows($record) as $row) {
            $expenses[] = [
                // Read by the two placeholders in the row. Not fields, so
                // nothing here is submitted or trusted on the way back: the
                // identity and the name of every line are re-derived from
                // the reconciliation when the form is saved.
                'label' => $row['unplanned']
                    ? $row['label'].' — '.__('admin.journey_departures.reconciliation_unplanned')
                    : $row['label'],
                'estimated_egp' => $row['estimated_egp'] === null
                    ? '—'
                    : Egp::formatWithCurrency($row['estimated_egp']),
                'status' => $row['status'],
                'amount_egp' => $row['amount_egp'],
                'incurred_on' => $row['incurred_on'],
                'notes' => $row['notes'],
            ];
        }

        return [
            'egp_per_usd' => $record->reporting_egp_per_usd ?? $record->reportingRate(),
            'cost_notes' => $record->actual_cost_notes,
            'expenses' => $expenses,
            'additional' => [],
            'transportation' => [
                'driver_id' => $record->driver_id,
                'fee_amount' => $record->agreed_transportation_fee_egp,
                'fee_notes' => $record->transportation_fee_notes,
            ],
            'guide' => [
                'tour_guide_id' => $record->tour_guide_id,
                'fee_amount' => $record->agreed_guide_fee_egp,
                'agreement_notes' => $record->tour_guide_agreement_notes,
            ],
        ];
    }

    /**
     * The form itself: the transportation agreement, the guide's where one
     * applies, the budgeted expenses as rows, and room for the unplanned.
     *
     * @return list<Component>
     */
    private static function costSheetSchema(JourneyDeparture $record): array
    {
        $lines = collect(self::workspace()->lines($record));
        $transportation = $lines->firstWhere('source', JourneyDepartureReconciliation::SOURCE_TRANSPORTATION);
        $guide = $lines->firstWhere('source', JourneyDepartureReconciliation::SOURCE_GUIDE);

        return [
            // ONE combined amount for the vehicle and the driver. There is
            // no vehicle field and no wage field anywhere in this form, and
            // that absence is the rule: a second place to record the van is
            // how the same money gets subtracted twice.
            Section::make(__('admin.journey_departures.cost_sheet_transportation'))
                ->description(__('admin.journey_departures.cost_sheet_transportation_hint'))
                ->columns(2)
                ->visible(self::canAgreeTransportation($record))
                ->schema([
                    Select::make('transportation.driver_id')
                        ->label(__('admin.journey_departures.field_driver'))
                        ->options(self::driverOptions($record))
                        ->searchable()
                        ->live(),
                    TextInput::make('transportation.fee_amount')
                        ->label(__('admin.journey_departures.field_agreed_transportation_fee_egp'))
                        ->helperText(__('admin.journey_departures.cost_sheet_estimated_was', [
                            'amount' => $transportation === null || $transportation['estimated_egp'] === null
                                ? '—'
                                : Egp::formatWithCurrency($transportation['estimated_egp']),
                        ]))
                        ->numeric()
                        ->minValue(0)
                        ->step('0.01')
                        ->suffix(Egp::CURRENCY)
                        ->required(fn (Get $get): bool => filled($get('transportation.driver_id'))),
                    // Advisory only. Where a driver is already out that day
                    // the office may well know why; nothing is refused on
                    // the strength of it.
                    Placeholder::make('driver_conflict')
                        ->hiddenLabel()
                        ->content(fn (Get $get): string => __('admin.journey_departures.driver_same_day_warning', [
                            'count' => self::driverConflicts($record, $get('transportation.driver_id')),
                        ]))
                        ->visible(fn (Get $get): bool => self::driverConflicts($record, $get('transportation.driver_id')) > 0)
                        ->columnSpanFull(),
                    // Also advisory. Four situations, one of them a warning
                    // and three of them statements of fact: a roomier
                    // vehicle is a legitimate substitution, not an error.
                    Placeholder::make('driver_vehicle_fit')
                        ->hiddenLabel()
                        ->content(fn (Get $get): string => self::driverFitMessage($record, $get('transportation.driver_id')) ?? '')
                        ->visible(fn (Get $get): bool => self::driverFitMessage($record, $get('transportation.driver_id')) !== null)
                        ->columnSpanFull(),
                    Textarea::make('transportation.fee_notes')
                        ->label(__('admin.journey_departures.field_transportation_fee_notes'))
                        ->rows(2)
                        ->maxLength(1000)
                        ->columnSpanFull(),
                ]),

            // Only where the journey's configuration and the customers'
            // choices say a guide applies to this departure. A departure
            // operator does not get to decide that here.
            Section::make(__('admin.journey_departures.cost_sheet_guide'))
                ->description(__('admin.journey_departures.cost_sheet_guide_hint'))
                ->columns(2)
                ->visible(self::canAgreeGuide($record))
                ->schema([
                    Select::make('guide.tour_guide_id')
                        ->label(__('admin.journey_departures.field_tour_guide'))
                        ->options(self::guideOptions($record))
                        ->searchable()
                        ->live(),
                    TextInput::make('guide.fee_amount')
                        ->label(__('admin.journey_departures.field_agreed_guide_fee_egp'))
                        ->helperText(__('admin.journey_departures.cost_sheet_estimated_was', [
                            'amount' => $guide === null || $guide['estimated_egp'] === null
                                ? '—'
                                : Egp::formatWithCurrency($guide['estimated_egp']),
                        ]))
                        ->numeric()
                        ->minValue(0)
                        ->step('0.01')
                        ->suffix(Egp::CURRENCY)
                        ->required(fn (Get $get): bool => filled($get('guide.tour_guide_id'))),
                    Textarea::make('guide.agreement_notes')
                        ->label(__('admin.journey_departures.field_tour_guide_agreement_notes'))
                        ->rows(2)
                        ->maxLength(1000)
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.journey_departures.cost_sheet_expenses'))
                ->description(__('admin.journey_departures.cost_sheet_expenses_hint'))
                ->visible(self::can('recordExpenses', $record))
                ->schema([
                    TextInput::make('egp_per_usd')
                        ->label(__('admin.journey_departures.actual_fx_rate'))
                        ->helperText(__('admin.journey_departures.actual_fx_helper'))
                        ->numeric()
                        ->minValue(0.0001)
                        ->maxValue(99999999.9999)
                        ->step('0.0001')
                        // Immutable once this operation has reported at a
                        // rate: letting it move would rewrite a historical
                        // margin without anybody editing a figure.
                        ->readOnly($record->reporting_egp_per_usd !== null)
                        ->required(fn (Get $get): bool => self::answersAnExpense($get)),

                    // The list IS the form. Rows are neither addable nor
                    // removable: they are the expenses this departure
                    // incurs, and the administrator answers them rather than
                    // choosing which ones to admit.
                    Repeater::make('expenses')
                        ->label(__('admin.journey_departures.cost_sheet_expenses'))
                        ->hiddenLabel()
                        ->addable(false)
                        ->deletable(false)
                        ->reorderable(false)
                        ->table([
                            TableColumn::make(__('admin.journey_departure_expenses.field_label')),
                            TableColumn::make(__('admin.journey_departures.reconciliation_estimated')),
                            TableColumn::make(__('admin.journey_departure_expenses.field_status')),
                            TableColumn::make(__('admin.journey_departure_expenses.field_amount')),
                        ])
                        ->schema([
                            // Named apart from the state keys they read.
                            // A placeholder that reads its OWN name asks
                            // Filament for its own state, which evaluates
                            // the content callback that asked — the kind of
                            // recursion that ends in an exhausted process
                            // rather than an error message.
                            Placeholder::make('label_display')
                                ->hiddenLabel()
                                ->content(fn (Get $get): string => (string) $get('label')),
                            Placeholder::make('estimated_display')
                                ->hiddenLabel()
                                ->content(fn (Get $get): string => (string) $get('estimated_egp')),
                            Select::make('status')
                                ->label(__('admin.journey_departure_expenses.field_status'))
                                ->hiddenLabel()
                                ->options(self::expenseStatusOptions())
                                ->selectablePlaceholder(false)
                                ->live(),
                            TextInput::make('amount_egp')
                                ->label(__('admin.journey_departure_expenses.field_amount'))
                                ->hiddenLabel()
                                ->numeric()
                                ->minValue(0)
                                ->step('0.01')
                                ->suffix(Egp::CURRENCY)
                                // Shown and required only where the answer
                                // carries a figure, so the form cannot
                                // produce the pair the action refuses.
                                ->visible(fn (Get $get): bool => $get('status') === ActualExpenseStatus::Incurred->value)
                                ->required(fn (Get $get): bool => $get('status') === ActualExpenseStatus::Incurred->value),
                        ])
                        ->visible(self::workspace()->costSheetRows($record) !== []),

                    // Real costs the budget did not foresee, in the same
                    // place as the rest. Not a separate subsystem.
                    Repeater::make('additional')
                        ->label(__('admin.journey_departures.cost_sheet_additional'))
                        ->helperText(__('admin.journey_departures.cost_sheet_additional_hint'))
                        ->addActionLabel(__('admin.journey_departures.cost_sheet_add_expense'))
                        ->defaultItems(0)
                        ->reorderable(false)
                        ->table([
                            TableColumn::make(__('admin.journey_departure_expenses.field_label')),
                            TableColumn::make(__('admin.journey_departure_expenses.field_status')),
                            TableColumn::make(__('admin.journey_departure_expenses.field_amount')),
                        ])
                        ->schema([
                            TextInput::make('label')
                                ->label(__('admin.journey_departure_expenses.field_label'))
                                ->hiddenLabel()
                                ->maxLength(255),
                            Select::make('status')
                                ->label(__('admin.journey_departure_expenses.field_status'))
                                ->hiddenLabel()
                                ->options(ActualExpenseStatus::options())
                                ->default(ActualExpenseStatus::Incurred->value)
                                ->selectablePlaceholder(false)
                                ->live(),
                            TextInput::make('amount_egp')
                                ->label(__('admin.journey_departure_expenses.field_amount'))
                                ->hiddenLabel()
                                ->numeric()
                                ->minValue(0)
                                ->step('0.01')
                                ->suffix(Egp::CURRENCY)
                                ->visible(fn (Get $get): bool => $get('status') === ActualExpenseStatus::Incurred->value)
                                ->required(fn (Get $get): bool => $get('status') === ActualExpenseStatus::Incurred->value),
                        ]),

                    Textarea::make('cost_notes')
                        ->label(__('admin.journey_departures.field_actual_cost_notes'))
                        ->rows(2)
                        ->maxLength(1000),
                ]),
        ];
    }

    /**
     * The submission, turned into what the orchestrating action expects.
     *
     * The identity and the label of every line come from the server's own
     * assembly of the sheet, keyed by the opaque item key — never from the
     * payload. The form may say what a cost WAS; it may not say what it was
     * FOR. A row the reconciliation no longer offers is dropped rather than
     * written against an item this departure does not incur.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function costSheetPayload(JourneyDeparture $record, array $data): array
    {
        $sheet = self::workspace()->costSheetRows($record);
        $submittedRows = array_values(array_filter((array) ($data['expenses'] ?? []), 'is_array'));

        // The sheet is not addable or removable, so the two lists are the
        // same length unless the journey's configuration changed while the
        // form was open. Refused rather than matched up approximately: a
        // figure written against the wrong expense is worse than a figure
        // not written.
        if ($submittedRows !== [] && count($submittedRows) !== count($sheet)) {
            throw new JourneyDepartureException(__('admin.journey_departures.error_cost_sheet_changed'));
        }

        $rows = [];

        foreach ($submittedRows as $index => $submitted) {
            $known = $sheet[$index];

            $rows[] = [
                'key' => $known['key'],
                'expense_id' => $known['expense_id'],
                'label' => $known['label'],
                'status' => $submitted['status'] ?? SaveDepartureOperationalCosts::UNANSWERED,
                'amount_egp' => $submitted['amount_egp'] ?? null,
                'incurred_on' => $submitted['incurred_on'] ?? $known['incurred_on'],
                'notes' => $submitted['notes'] ?? $known['notes'],
            ];
        }

        $additional = [];

        foreach ((array) ($data['additional'] ?? []) as $submitted) {
            if (! is_array($submitted)) {
                continue;
            }

            $additional[] = [
                ...$submitted,
                'incurred_on' => $submitted['incurred_on'] ?? $record->departure_date?->toDateString(),
            ];
        }

        return [
            'egp_per_usd' => $data['egp_per_usd'] ?? null,
            'cost_notes' => $data['cost_notes'] ?? null,
            'transportation' => $data['transportation'] ?? null,
            'guide' => $data['guide'] ?? null,
            'expenses' => $rows,
            'additional' => $additional,
        ];
    }

    /**
     * Whether anything on the sheet is being answered with an amount, which
     * is the only case the reporting rate is needed for.
     */
    private static function answersAnExpense(Get $get): bool
    {
        foreach ([...(array) $get('expenses'), ...(array) $get('additional')] as $row) {
            if (is_array($row) && filled($row['status'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The four answers, plus the absence of one.
     *
     * "Not answered yet" is first and is what an untouched line stays on. It
     * writes no record, so the line stays visibly unentered rather than
     * becoming a zero nobody typed.
     *
     * @return array<string, string>
     */
    private static function expenseStatusOptions(): array
    {
        return [
            SaveDepartureOperationalCosts::UNANSWERED => __('admin.journey_departures.cost_sheet_unanswered'),
            ...ActualExpenseStatus::options(),
        ];
    }

    /**
     * Whether the transportation agreement may still be made or changed.
     *
     * Not after the departure has run: the earning was frozen at completion
     * and the agreement behind it is history.
     */
    private static function canAgreeTransportation(JourneyDeparture $record): bool
    {
        return self::can('assignDriver', $record)
            && $record->status->acceptsAssignmentChanges()
            && $record->transportation_fee_earned_egp === null;
    }

    /** Whether a guide applies here and their fee may still be agreed. */
    private static function canAgreeGuide(JourneyDeparture $record): bool
    {
        return self::can('assignTourGuide', $record)
            && $record->requiresGuideService()
            && $record->status->acceptsAssignmentChanges()
            && ! $record->isTourGuidePaid();
    }

    private static function workspace(): JourneyDepartureWorkspace
    {
        return app(JourneyDepartureWorkspace::class);
    }

    /**
     * Run a domain action and report what it did.
     *
     * The message may be a sentence, or a callable given the action's own
     * result — so an operation over several records can say which records,
     * rather than a fixed sentence written for one.
     */
    private static function run(callable $handler, string|callable $successMessage): void
    {
        $admin = auth('admin')->user();

        if (! $admin instanceof Admin) {
            return;
        }

        try {
            $result = $handler($admin);
        } catch (JourneyDepartureException|JourneyBookingException|DomainException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title(is_callable($successMessage) ? $successMessage($result) : $successMessage)
            ->success()
            ->send();
    }

    private static function can(string $ability, JourneyDeparture $record): bool
    {
        return (bool) auth('admin')->user()?->can($ability, $record);
    }
}
