<?php

namespace App\Filament\Resources\JourneyBookingResource\Actions;

use App\Actions\Journeys\AssignJourneyDriver;
use App\Actions\Journeys\AssignTourGuide;
use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CompleteJourneyBooking;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\OverrideJourneyBookingPrice;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\RecordTourGuidePayment;
use App\Actions\Journeys\UpdateJourneyBookingSchedule;
use App\Enums\Journeys\DriverCompensationType;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Journeys\ReviewQrCode;
use App\Support\Transportation\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The dashboard's buttons for a journey booking.
 *
 * One definition per action, shared by the table row and the detail page's
 * header, so the two can never drift into offering different rules.
 *
 * Each button carries two independent gates. `visible()` decides whether it
 * is worth showing — the administrator holds the permission AND the booking
 * is in a state where the move is legal. The handler then calls the domain
 * action, which checks everything again and refuses on its own terms: the
 * button is a shortcut to the rule, never the rule itself, so a stale page
 * cannot drive a booking somewhere its lifecycle forbids.
 *
 * Nothing here writes to the model directly. Everything goes through
 * App\Actions\Journeys, which is also what writes the activity trail.
 */
class JourneyBookingActions
{
    public static function changeTravelDate(): Action
    {
        return Action::make('changeTravelDate')
            ->label(__('admin.journey_bookings.action_change_date'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->fillForm(fn (JourneyBooking $record): array => ['travel_date' => $record->travel_date])
            ->schema(fn (JourneyBooking $record): array => [
                DatePicker::make('travel_date')
                    ->label(__('admin.journey_bookings.travel_date'))
                    ->required()
                    ->minDate(now()->startOfDay()),
                // What the same party would be quoted for a new date, beside
                // what they were quoted originally. Shown, never applied:
                // moving the price is its own recorded decision.
                Placeholder::make('requote')
                    ->label(__('admin.journey_bookings.requote'))
                    ->content(function (Get $get) use ($record): HtmlString {
                        // A copy carrying the proposed date, so the quote is
                        // for what the administrator is about to choose —
                        // and so nothing is written while they look at it.
                        $proposed = $record->replicate();
                        $proposed->travel_date = $get('travel_date') ?: $record->travel_date;
                        $proposed->setRelation('children', $record->children);
                        $proposed->setRelation('journey', $record->journey);

                        $quote = app(JourneyBookingPricing::class)->requote($proposed);

                        return new HtmlString(e(
                            $quote->total === null ? '—' : Money::formatWithCurrency($quote->total)
                        ));
                    }),
            ])
            ->visible(fn (JourneyBooking $record): bool => self::can('update', $record)
                && ! $record->isConfirmed()
                && ! $record->status->isFinal())
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(UpdateJourneyBookingSchedule::class)->handle($record, $admin, $data['travel_date']),
                __('admin.journey_bookings.action_change_date'),
            ));
    }

    public static function agreePrice(): Action
    {
        return Action::make('agreePrice')
            ->label(__('admin.journey_bookings.action_agree_price'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('warning')
            ->fillForm(fn (JourneyBooking $record): array => [
                'amount' => $record->final_price_amount ?? $record->original_price_amount,
            ])
            ->schema(fn (JourneyBooking $record): array => [
                Placeholder::make('original')
                    ->label(__('admin.journey_bookings.original_price'))
                    ->content(fn (): string => $record->original_price_amount === null
                        ? '—'
                        : Money::formatWithCurrency($record->original_price_amount)),
                TextInput::make('amount')
                    ->label(__('admin.journey_bookings.final_price'))
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->maxValue(99999999.99),
                Textarea::make('reason')
                    ->label(__('admin.journey_bookings.price_override_reason'))
                    // Required, and not as a formality: this figure is what
                    // the driver will collect in cash, and "why is this one
                    // 400 less" has to have an answer months later.
                    ->required()
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyBooking $record): bool => self::can('agreePrice', $record)
                && $record->status->allowsPriceNegotiation())
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(OverrideJourneyBookingPrice::class)
                    ->handle($record, $admin, $data['amount'], $data['reason']),
                __('admin.journey_bookings.action_agree_price'),
            ));
    }

    public static function assignDriver(): Action
    {
        return Action::make('assignJourneyDriver')
            ->label(__('admin.journey_bookings.action_assign_driver'))
            ->icon(Heroicon::OutlinedTruck)
            ->color('info')
            ->fillForm(fn (JourneyBooking $record): array => [
                'driver_id' => $record->driver_id,
                'compensation_type' => $record->driver_compensation_type?->value ?? DriverCompensationType::Fixed->value,
                'amount' => $record->driver_compensation_amount,
                'percentage' => $record->driver_compensation_percentage,
            ])
            ->schema(fn (JourneyBooking $record): array => [
                Select::make('driver_id')
                    ->label(__('admin.journey_bookings.driver'))
                    ->options(self::driverOptions($record))
                    ->searchable()
                    ->required(),
                Select::make('compensation_type')
                    ->label(__('admin.journey_bookings.driver_compensation_type'))
                    ->options(DriverCompensationType::options())
                    ->default(DriverCompensationType::Fixed->value)
                    ->live()
                    ->required()
                    // Journey work is negotiated per booking: the transfer
                    // commission percentage is never offered as a default.
                    ->helperText(__('admin.journey_bookings.driver_compensation_pending')),
                TextInput::make('amount')
                    ->label(__('admin.journey_bookings.driver_compensation_amount'))
                    ->numeric()
                    ->minValue(0)
                    ->visible(fn (Get $get): bool => $get('compensation_type') === DriverCompensationType::Fixed->value)
                    ->required(fn (Get $get): bool => $get('compensation_type') === DriverCompensationType::Fixed->value),
                TextInput::make('percentage')
                    ->label(__('admin.journey_bookings.driver_compensation_percentage_value'))
                    ->numeric()
                    ->suffix('%')
                    ->minValue(0)
                    ->maxValue(100)
                    ->visible(fn (Get $get): bool => $get('compensation_type') === DriverCompensationType::Percentage->value)
                    ->required(fn (Get $get): bool => $get('compensation_type') === DriverCompensationType::Percentage->value),
            ])
            ->visible(fn (JourneyBooking $record): bool => self::can('assignDriver', $record)
                && ! $record->status->isFinal())
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(AssignJourneyDriver::class)->handle(
                    $record,
                    $admin,
                    Driver::query()->findOrFail($data['driver_id']),
                    $data,
                ),
                __('admin.journey_bookings.action_assign_driver'),
            ));
    }

    public static function assignTourGuide(): Action
    {
        return Action::make('assignTourGuide')
            ->label(__('admin.journey_bookings.action_assign_guide'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->color('info')
            ->fillForm(fn (JourneyBooking $record): array => [
                'tour_guide_id' => $record->tour_guide_id,
                'fee_amount' => $record->tour_guide_fee_amount,
                'agreement_notes' => $record->tour_guide_agreement_notes,
            ])
            ->schema(fn (JourneyBooking $record): array => [
                Select::make('tour_guide_id')
                    ->label(__('admin.journey_bookings.tour_guide'))
                    ->options(self::guideOptions($record))
                    ->searchable()
                    ->required(),
                TextInput::make('fee_amount')
                    ->label(__('admin.journey_bookings.tour_guide_fee'))
                    ->numeric()
                    ->required()
                    ->minValue(0)
                    ->helperText(__('admin.journey_bookings.tour_guide_agreement_notes')),
                Textarea::make('agreement_notes')
                    ->label(__('admin.journey_bookings.tour_guide_agreement_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyBooking $record): bool => self::can('assignTourGuide', $record)
                && ! $record->status->isFinal()
                && ! $record->isTourGuidePaid())
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(AssignTourGuide::class)->handle(
                    $record,
                    $admin,
                    TourGuide::query()->findOrFail($data['tour_guide_id']),
                    $data,
                ),
                __('admin.journey_bookings.action_assign_guide'),
            ));
    }

    public static function confirm(): Action
    {
        return Action::make('confirmJourneyBooking')
            ->label(__('admin.journey_bookings.action_confirm'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            // Said out loud on the confirmation modal, because this is the
            // single most common place to assume money has moved.
            ->modalDescription(__('admin.journey_bookings.tour_guide_unpaid'))
            ->visible(fn (JourneyBooking $record): bool => self::can('confirm', $record)
                && $record->status->canTransitionTo(JourneyBookingStatus::Confirmed))
            ->action(fn (JourneyBooking $record) => self::run(
                fn (Admin $admin) => app(ConfirmJourneyBooking::class)->handle($record, $admin),
                __('admin.journey_bookings.action_confirm'),
            ));
    }

    public static function complete(): Action
    {
        return Action::make('completeJourneyBooking')
            ->label(__('admin.journey_bookings.action_complete'))
            ->icon(Heroicon::OutlinedFlag)
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (JourneyBooking $record): bool => self::can('complete', $record)
                && $record->status->canTransitionTo(JourneyBookingStatus::Completed))
            ->action(fn (JourneyBooking $record) => self::run(
                fn (Admin $admin) => app(CompleteJourneyBooking::class)->handle($record, $admin),
                __('admin.journey_bookings.action_complete'),
            ));
    }

    public static function cancel(): Action
    {
        return Action::make('cancelJourneyBooking')
            ->label(__('admin.journey_bookings.action_cancel'))
            ->icon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->schema(fn (JourneyBooking $record): array => [
                Placeholder::make('notice')
                    ->label(__('admin.journey_bookings.cancellation_reason'))
                    ->content(fn (): HtmlString => new HtmlString(e(
                        $record->hasFreeCancellationNotice()
                            ? __('admin.journey_bookings.cancellation_free_notice', ['hours' => JourneyBooking::FREE_CANCELLATION_NOTICE_HOURS])
                            : __('admin.journey_bookings.cancellation_late_notice', ['hours' => JourneyBooking::FREE_CANCELLATION_NOTICE_HOURS])
                    ))),
                Placeholder::make('records')
                    ->label('')
                    ->content(__('admin.journey_bookings.cancellation_keeps_records')),
                Textarea::make('reason')
                    ->label(__('admin.journey_bookings.cancellation_reason'))
                    ->required()
                    ->rows(3)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyBooking $record): bool => self::can('cancel', $record)
                && $record->status->canTransitionTo(JourneyBookingStatus::Cancelled))
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(CancelJourneyBooking::class)->handle($record, $admin, $data['reason']),
                __('admin.journey_bookings.action_cancel'),
            ));
    }

    // ── Money ───────────────────────────────────────────────────────────

    public static function payTourGuide(): Action
    {
        return Action::make('payTourGuide')
            ->label(__('admin.journey_bookings.action_pay_guide'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('warning')
            ->schema(fn (JourneyBooking $record): array => [
                Placeholder::make('agreed')
                    ->label(__('admin.journey_bookings.tour_guide_fee'))
                    ->content(fn (): string => $record->tour_guide_fee_amount === null
                        ? '—'
                        : Money::formatWithCurrency($record->tour_guide_fee_amount)),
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
            ->visible(fn (JourneyBooking $record): bool => self::can('payTourGuide', $record)
                && $record->tour_guide_id !== null
                && ! $record->isTourGuidePaid()
                && ! $record->isCancelled())
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(RecordTourGuidePayment::class)->handle($record, $admin, $data),
                __('admin.journey_bookings.action_pay_guide'),
            ));
    }

    public static function recordCollection(): Action
    {
        return Action::make('recordJourneyCollection')
            ->label(__('admin.journey_bookings.action_record_collection'))
            ->icon(Heroicon::OutlinedCurrencyDollar)
            ->color('success')
            ->schema(fn (JourneyBooking $record): array => [
                Placeholder::make('agreed')
                    ->label(__('admin.journey_bookings.final_price'))
                    ->content(fn (): string => $record->final_price_amount === null
                        ? '—'
                        : Money::formatWithCurrency($record->final_price_amount)),
                DateTimePicker::make('collected_at')
                    ->label(__('admin.journey_bookings.collected_at'))
                    ->seconds(false)
                    ->default(now()),
                Textarea::make('notes')
                    ->label(__('admin.journey_bookings.admin_notes'))
                    ->rows(2)
                    ->maxLength(1000),
            ])
            ->visible(fn (JourneyBooking $record): bool => (bool) auth('admin')->user()?->holdsPermission('journey_finance.record_collection')
                && $record->final_price_amount !== null
                && ! $record->isCustomerCollected()
                && ! $record->isCancelled())
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(RecordJourneyCustomerCollection::class)->handle($record, $admin, $data),
                __('admin.journey_bookings.action_record_collection'),
            ));
    }

    // ── The booking's own photographs ───────────────────────────────────

    /**
     * Uploading and reordering the photographs taken on this journey.
     *
     * Not the catalogue's gallery: those are marketing photographs of the
     * journey as a product, and these are pictures of one family's day.
     * They go to the private disk, are never published automatically, and
     * reach a browser only through a route that checks the review token or
     * an approved review (see JourneyPhotoController).
     *
     * They may be added during the journey or long afterwards — a review
     * already submitted can have photographs attached to it later, which is
     * the ordinary case rather than the exception.
     */
    public static function managePhotos(): Action
    {
        return EditAction::make('manageBookingPhotos')
            ->label(__('admin.journey_bookings.section_photos'))
            ->icon(Heroicon::OutlinedPhoto)
            ->color('gray')
            ->modalHeading(__('admin.journey_bookings.section_photos'))
            ->schema([
                SpatieMediaLibraryFileUpload::make('booking_photos')
                    ->label(__('admin.journey_bookings.section_photos'))
                    ->collection(JourneyBooking::PHOTO_COLLECTION)
                    ->disk('local')
                    ->image()
                    ->multiple()
                    ->reorderable()
                    ->appendFiles()
                    ->maxFiles(40)
                    // Bounded on purpose: these arrive from phones, and a
                    // fifteen-megabyte original helps nobody on a review
                    // page opened on mobile data.
                    ->maxSize(8192)
                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                    ->columnSpanFull(),
            ])
            ->visible(fn (JourneyBooking $record): bool => self::can('managePhotos', $record));
    }

    // ── The customer's review link ──────────────────────────────────────

    /** Downloads the booking's QR code as an SVG, generated here and now. */
    public static function downloadQrCode(): Action
    {
        return Action::make('downloadReviewQr')
            ->label(__('admin.journey_bookings.review_qr_download'))
            ->icon(Heroicon::OutlinedQrCode)
            ->color('gray')
            ->visible(fn (JourneyBooking $record): bool => self::can('view', $record) && $record->allowsReviewAccess())
            ->action(function (JourneyBooking $record): StreamedResponse {
                $svg = ReviewQrCode::svg($record->reviewUrl());

                return response()->streamDownload(
                    fn () => print ($svg),
                    ReviewQrCode::filename($record->reference),
                    ['Content-Type' => 'image/svg+xml'],
                );
            });
    }

    /** Opens WhatsApp with the review link already written into a message. */
    public static function shareOnWhatsapp(): Action
    {
        return Action::make('shareReviewOnWhatsapp')
            ->label(__('admin.journey_bookings.review_whatsapp'))
            ->icon(Heroicon::OutlinedChatBubbleLeftRight)
            ->color('success')
            ->url(fn (JourneyBooking $record): string => $record->reviewWhatsappUrl())
            ->openUrlInNewTab()
            ->visible(fn (JourneyBooking $record): bool => self::can('view', $record) && $record->allowsReviewAccess());
    }

    // ── Shared plumbing ─────────────────────────────────────────────────

    /**
     * Runs a domain action as the signed-in administrator and turns its
     * refusal into a notification. Both exception families are caught
     * because a button does not know, or need to know, whether the rule it
     * tripped was a lifecycle rule or an accounting one.
     */
    private static function run(callable $handler, string $successMessage): void
    {
        $admin = auth('admin')->user();

        if (! $admin instanceof Admin) {
            return;
        }

        try {
            $handler($admin);
        } catch (JourneyBookingException|JourneyFinanceException|DomainException $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($successMessage)->success()->send();
    }

    private static function can(string $ability, JourneyBooking $record): bool
    {
        return (bool) auth('admin')->user()?->can($ability, $record);
    }

    /**
     * Active drivers. One already on the booking stays in the list even if
     * they have since been deactivated, so the select can show the current
     * assignment.
     *
     * @return array<int, string>
     */
    private static function driverOptions(JourneyBooking $record): array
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
     * whether they are already out on another journey that day — shown as
     * help rather than enforced, because a guide's own day is theirs to
     * arrange and the office may know something this table does not.
     *
     * @return array<int, string>
     */
    private static function guideOptions(JourneyBooking $record): array
    {
        $date = $record->travel_date->toDateString();

        return TourGuide::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('is_active', true)
                ->orWhere('id', $record->tour_guide_id))
            ->withCount(['journeyBookings as same_day_count' => fn (Builder $query) => $query
                ->whereDate('travel_date', $date)
                ->whereNull('cancelled_at')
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
}
