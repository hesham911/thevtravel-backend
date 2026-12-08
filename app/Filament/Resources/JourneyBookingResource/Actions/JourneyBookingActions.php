<?php

namespace App\Filament\Resources\JourneyBookingResource\Actions;

use App\Actions\Journeys\CancelJourneyBooking;
use App\Actions\Journeys\CompleteJourneyDeparture;
use App\Actions\Journeys\ConfirmJourneyBooking;
use App\Actions\Journeys\OverrideJourneyBookingPrice;
use App\Actions\Journeys\RecordJourneyCustomerCollection;
use App\Actions\Journeys\UpdateJourneyBookingSchedule;
use App\Enums\Journeys\CollectionRecipient;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\Admin;
use App\Models\Driver;
use App\Models\JourneyBooking;
use App\Services\Journeys\JourneyBookingPricing;
use App\Support\Journeys\JourneyBusinessDate;
use App\Support\Journeys\JourneyLabel;
use App\Support\Journeys\ReviewQrCode;
use App\Support\Transportation\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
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
                    ->minDate(JourneyBusinessDate::today()->toDateString()),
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
                // Shown only once money has come in, because then the figure
                // below has a floor and the administrator should see it
                // before typing rather than after being refused.
                Placeholder::make('collected')
                    ->label(__('admin.journey_collections.collected_so_far'))
                    ->content(fn (): string => Money::formatWithCurrency($record->collectedAmount()))
                    ->visible(fn (): bool => Money::isPositive($record->collectedAmount())),
                TextInput::make('amount')
                    ->label(__('admin.journey_bookings.final_price'))
                    ->numeric()
                    ->required()
                    // Never below what the customer has already paid: that
                    // would leave them owed a refund nothing here will pay.
                    ->minValue(fn (): string => $record->collectedAmount())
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
                // Confirmed bookings included: a price renegotiated after
                // confirmation is ordinary, and the alternative an
                // administrator was left with was cancel-and-rebook.
                && $record->status->allowsCommercialAdjustment())
            ->action(fn (JourneyBooking $record, array $data) => self::run(
                fn (Admin $admin) => app(OverrideJourneyBookingPrice::class)
                    ->handle($record, $admin, $data['amount'], $data['reason']),
                __('admin.journey_bookings.action_agree_price'),
            ));
    }

    /**
     * Recording the commercial agreement — the most consequential button on
     * this screen, and the one with the worst description in the panel.
     *
     * Its entire modal description was the string "Not paid yet", borrowed
     * from a label about whether the GUIDE had been paid. The code comment
     * beside it said it was meant to warn that no money had moved. An
     * administrator about to commit the company to a price was reading a
     * two-word fragment about somebody else's wages, and the price itself
     * was nowhere on the modal.
     *
     * So the modal now states the agreement: who, which journey, when, how
     * many travellers, the figure, what has been collected and what is
     * still owed. And it says what confirming does NOT do — no departure,
     * no driver, no guide, no payment — because every one of those is a
     * separate recorded decision and three of them are what people assume
     * this button performs.
     *
     * Nothing about the rule changes. The same permission, the same
     * lifecycle transition, the same action; a booking may still be
     * confirmed long before anything operational is arranged, which is how
     * the business works.
     */
    public static function confirm(): Action
    {
        return Action::make('confirmJourneyBooking')
            ->label(__('admin.journey_bookings.action_confirm'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading(__('admin.journey_bookings.confirm_heading'))
            ->modalDescription(fn (JourneyBooking $record): HtmlString => self::confirmationSummary($record))
            ->modalSubmitActionLabel(__('admin.journey_bookings.confirm_submit'))
            ->visible(fn (JourneyBooking $record): bool => self::can('confirm', $record)
                && $record->status->canTransitionTo(JourneyBookingStatus::Confirmed))
            ->action(fn (JourneyBooking $record) => self::run(
                fn (Admin $admin) => app(ConfirmJourneyBooking::class)->handle($record, $admin),
                __('admin.journey_bookings.action_confirm'),
            ));
    }

    /**
     * The agreement being recorded, in the words it would be read out in.
     *
     * The money is behind `journey_bookings.view_financials`, as it is
     * everywhere else: an operator who may confirm a booking but not read
     * the company's figures gets the agreement without the amounts rather
     * than a modal they cannot act on.
     *
     * Every amount is derived — the agreed price, what the collections add
     * up to, and the difference. None of the three is stored as a separate
     * number anywhere, and nothing here writes.
     */
    private static function confirmationSummary(JourneyBooking $record): HtmlString
    {
        $lines = [
            __('admin.journey_bookings.customer_full_name') => $record->customer_full_name,
            __('admin.journey_bookings.journey') => $record->journey === null
                ? '—'
                : JourneyLabel::for($record->journey),
            __('admin.journey_bookings.travel_date') => $record->travel_date?->translatedFormat('M j, Y') ?? '—',
            __('admin.journey_bookings.party') => (string) $record->total_travellers,
        ];

        if (auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')) {
            $agreed = $record->payablePrice();

            $lines[__('admin.journey_bookings.confirm_agreed_price')] = Money::isZero($agreed)
                && $record->final_price_amount === null
                && $record->original_price_amount === null
                // A booking priced on request has no figure yet. Said as
                // such: a zero here would read as a free journey.
                ? __('admin.journey_bookings.confirm_price_not_agreed')
                : Money::formatWithCurrency($agreed);

            $lines[__('admin.journey_collections.collected_so_far')] = Money::formatWithCurrency($record->collectedAmount());
            $lines[__('admin.journey_bookings.confirm_outstanding')] = Money::formatWithCurrency($record->outstandingCustomerAmount());
        }

        $rows = '';

        foreach ($lines as $label => $value) {
            $rows .= '<div class="flex items-baseline justify-between gap-4 border-b border-gray-100 py-1 dark:border-white/5">'
                .'<dt class="text-gray-500 dark:text-gray-400">'.e($label).'</dt>'
                .'<dd class="text-end font-medium" dir="auto">'.e($value).'</dd>'
                .'</div>';
        }

        return new HtmlString(
            '<p>'.e(__('admin.journey_bookings.confirm_records_agreement')).'</p>'
            .'<dl class="my-3 space-y-0 text-sm">'.$rows.'</dl>'
            .'<p class="text-sm">'.e(__('admin.journey_bookings.confirm_does_not')).'</p>'
        );
    }

    /**
     * There is deliberately NO complete-booking button here.
     *
     * A booking is performed because the van it was on went out, which is one
     * event and is recorded in one place: the departure's own completion
     * action, which completes the departure and every booking that travelled
     * on it inside a single transaction. A per-booking button meant an
     * administrator had to remember to press it for each customer and then
     * close the departure, and every forgotten click left a state the business
     * does not have — a performed departure whose customers are still merely
     * confirmed, or completed bookings on an operation nobody closed and no
     * driver was ever owed for.
     *
     * @see CompleteJourneyDeparture
     */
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

    /**
     * Records one customer payment — not "the" payment.
     *
     * A family pays a deposit when they book and the balance on the morning,
     * sometimes to the office by transfer and sometimes in cash to the driver
     * at the hotel. Each of those is its own receipt with its own date, its
     * own recipient and its own reference, so the button stays available until
     * the booking is paid in full and every press adds a line rather than
     * overwriting one.
     *
     * Who received the money is the field that matters most and is therefore
     * asked explicitly rather than inferred: money a driver took is cash the
     * company is owed back and shows on that driver's balance, while money
     * paid into the office creates no driver debt at all. Guessing it from
     * whoever happens to be assigned to the departure would invent a debt the
     * driver never incurred.
     *
     * The amount defaults to what is still outstanding, because paying the
     * balance is the common case, and the domain action refuses anything above
     * it. The idempotency key is generated when the modal opens, so a
     * double-submitted form records one payment and not two.
     */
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
                Placeholder::make('collected')
                    ->label(__('admin.journey_collections.collected_so_far'))
                    ->content(fn (): string => Money::formatWithCurrency($record->collectedAmount())),
                Placeholder::make('outstanding')
                    ->label(__('admin.journey_collections.outstanding'))
                    ->content(fn (): string => Money::formatWithCurrency($record->outstandingCustomerAmount())),
                TextInput::make('amount')
                    ->label(__('admin.journey_collections.amount'))
                    ->helperText(__('admin.journey_collections.amount_hint'))
                    ->numeric()
                    ->minValue(0.01)
                    // The whole remaining balance, which is what a final
                    // payment is. Partial amounts are typed over it.
                    ->default(fn (): string => $record->outstandingCustomerAmount())
                    ->maxValue(fn (): string => $record->outstandingCustomerAmount())
                    ->prefix(Money::CURRENCY)
                    ->required(),
                Select::make('received_by')
                    ->label(__('admin.journey_collections.received_by'))
                    ->helperText(__('admin.journey_collections.recipient_hint'))
                    ->options(CollectionRecipient::options())
                    // The company, because it is the answer that cannot
                    // fabricate an obligation for somebody else.
                    ->default(CollectionRecipient::Company->value)
                    ->selectablePlaceholder(false)
                    ->live()
                    ->required(),
                Select::make('driver_id')
                    ->label(__('admin.journey_collections.driver'))
                    ->helperText(__('admin.journey_collections.driver_hint'))
                    ->options(fn (): array => Driver::query()
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->searchable()
                    ->default(fn (): ?int => $record->departure?->driver_id)
                    // Asked only when a driver is holding the money, and
                    // required then: a driver custody record with no driver
                    // names nobody to collect it from.
                    ->visible(fn (Get $get): bool => $get('received_by') === CollectionRecipient::Driver->value)
                    ->required(fn (Get $get): bool => $get('received_by') === CollectionRecipient::Driver->value),
                TextInput::make('payment_reference')
                    ->label(__('admin.journey_collections.payment_reference'))
                    ->helperText(__('admin.journey_collections.payment_reference_hint'))
                    ->maxLength(100),
                DateTimePicker::make('collected_at')
                    ->label(__('admin.journey_bookings.collected_at'))
                    ->seconds(false)
                    ->default(now()),
                Textarea::make('notes')
                    ->label(__('admin.journey_bookings.admin_notes'))
                    ->rows(2)
                    ->maxLength(1000),
                // Not shown to anybody: generated once per opened modal so a
                // resubmitted form is recognised as the same payment.
                Hidden::make('idempotency_key')
                    ->default(fn (): string => (string) Str::uuid()),
            ])
            ->visible(fn (JourneyBooking $record): bool => (bool) auth('admin')->user()?->holdsPermission('journey_finance.record_collection')
                // A price must be agreed before money can be collected
                // against it, but completion is NOT a condition: a family may
                // pay the balance days after they travelled.
                && ($record->final_price_amount !== null || $record->original_price_amount !== null)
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
}
