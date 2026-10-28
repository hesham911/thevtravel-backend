<?php

namespace App\Filament\Resources;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Filament\Resources\JourneyBookingResource\Actions\JourneyBookingActions;
use App\Filament\Resources\JourneyBookingResource\Pages\CreateJourneyBooking as CreateJourneyBookingPage;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\JourneyBookingResource\Pages\ViewJourneyBooking;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Models\TourGuide;
use App\Support\Journeys\ReviewQrCode;
use App\Support\Transportation\Money;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\HtmlString;

/**
 * Journey bookings: the request a guest sent or an administrator took, and
 * everything that happened to it afterwards.
 *
 * Three things shape this screen.
 *
 * It is read-mostly. The fields a booking carries are written by the domain
 * actions in App\Actions\Journeys, each behind its own permission and each
 * leaving a trail — so the record page is an infolist with buttons, not an
 * editable form. The one form here creates a booking by hand, and it runs
 * through exactly the same action a guest's request does.
 *
 * The money is a permission of its own. An operator who schedules journeys
 * has no business reading what the company pays its guides, so the whole
 * financial section is gated on `journey_bookings.view_financials` rather
 * than on being able to see the booking.
 *
 * Nothing on it may be read as evidence of anything else. The status says
 * whether the journey happened; the guide's payment, the customer's cash
 * and the driver's settlement are three further facts, each shown
 * separately and each with its own words, because the quickest way to lose
 * money here is to read one of them as another.
 */
class JourneyBookingResource extends Resource
{
    protected static ?string $model = JourneyBooking::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function getNavigationLabel(): string
    {
        return __('admin.journey_bookings.plural_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.journey_bookings.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.journey_bookings.plural_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.journey_bookings.navigation_group');
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = static::getModel()::query()
            ->where('status', JourneyBookingStatus::Pending->value)
            ->count();

        return $pending === 0 ? null : (string) $pending;
    }

    /**
     * The by-hand booking form.
     *
     * Only what a customer supplies: the journey, the date, who is
     * travelling and how to reach them. No price, no driver, no guide — the
     * price is calculated by the backend exactly as it is for a guest, and
     * the assignments are their own recorded decisions afterwards.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.journey_bookings.section_travel'))
                ->columns(2)
                ->schema([
                    Select::make('journey_id')
                        ->label(__('admin.journey_bookings.journey'))
                        ->options(fn (): array => Journey::query()
                            ->published()
                            ->orderBy('slug')
                            ->pluck('slug', 'id')
                            ->all())
                        ->searchable()
                        ->required(),
                    DatePicker::make('travel_date')
                        ->label(__('admin.journey_bookings.travel_date'))
                        ->required()
                        ->minDate(now()->startOfDay()),
                    TextInput::make('adults_count')
                        ->label(__('admin.journey_bookings.adults_count'))
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->maxValue(30)
                        ->default(2),
                    Repeater::make('children')
                        ->label(__('admin.journey_bookings.children_ages'))
                        ->schema([
                            TextInput::make('age')
                                ->label(__('admin.journey_bookings.children_ages'))
                                ->numeric()
                                ->required()
                                ->minValue(0)
                                ->maxValue(17),
                        ])
                        ->addActionLabel(__('admin.journey_bookings.children_count'))
                        ->default([])
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.journey_bookings.section_customer'))
                ->columns(2)
                ->schema([
                    TextInput::make('full_name')
                        ->label(__('admin.journey_bookings.customer_full_name'))
                        ->required()
                        ->maxLength(255),
                    TextInput::make('phone_country_code')
                        ->label(__('admin.journey_bookings.customer_phone'))
                        ->required()
                        ->default('+20')
                        ->maxLength(8),
                    TextInput::make('phone_number')
                        ->label(__('admin.journey_bookings.customer_phone'))
                        ->tel()
                        ->required()
                        ->maxLength(24),
                    TextInput::make('email')
                        ->label(__('admin.journey_bookings.customer_email'))
                        ->email()
                        ->maxLength(255),
                    Textarea::make('notes')
                        ->label(__('admin.journey_bookings.customer_notes'))
                        ->rows(2)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                    Textarea::make('admin_notes')
                        ->label(__('admin.journey_bookings.admin_notes'))
                        ->rows(2)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.journey_bookings.section_travel'))
                ->columns(3)
                ->schema([
                    TextEntry::make('reference')->label(__('admin.journey_bookings.reference'))->copyable(),
                    TextEntry::make('status')
                        ->label(__('admin.journey_bookings.status_pending'))
                        ->badge()
                        ->formatStateUsing(fn (JourneyBookingStatus $state): string => $state->label())
                        ->color(fn (JourneyBookingStatus $state): string => $state->color()),
                    TextEntry::make('source')
                        ->label(__('admin.journey_bookings.source'))
                        ->formatStateUsing(fn (string $state): string => __('admin.journey_bookings.source_'.$state)),
                    TextEntry::make('journey.title')->label(__('admin.journey_bookings.journey')),
                    TextEntry::make('travel_date')->label(__('admin.journey_bookings.travel_date'))->date(),
                    TextEntry::make('requested_travel_date')
                        ->label(__('admin.journey_bookings.requested_travel_date'))
                        ->date()
                        // Only worth showing once it differs: what the
                        // customer first asked for stays answerable.
                        ->visible(fn (JourneyBooking $record): bool => ! $record->requested_travel_date->equalTo($record->travel_date)),
                    TextEntry::make('adults_count')->label(__('admin.journey_bookings.adults_count')),
                    TextEntry::make('children_ages')
                        ->label(__('admin.journey_bookings.children_ages'))
                        ->state(fn (JourneyBooking $record): string => $record->children
                            ->map(fn (JourneyBookingChild $child): string => (string) $child->age)
                            ->implode(', '))
                        ->placeholder('-'),
                ]),

            Section::make(__('admin.journey_bookings.section_customer'))
                ->columns(2)
                ->schema([
                    TextEntry::make('customer_full_name')->label(__('admin.journey_bookings.customer_full_name')),
                    TextEntry::make('customer_phone_e164')
                        ->label(__('admin.journey_bookings.customer_phone'))
                        ->url(fn (JourneyBooking $record): string => $record->whatsapp_url)
                        ->openUrlInNewTab(),
                    TextEntry::make('customer_email')->label(__('admin.journey_bookings.customer_email'))->placeholder('-'),
                    TextEntry::make('customer_notes')
                        ->label(__('admin.journey_bookings.customer_notes'))
                        ->placeholder('-')
                        ->columnSpanFull(),
                    TextEntry::make('admin_notes')
                        ->label(__('admin.journey_bookings.admin_notes'))
                        ->placeholder('-')
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.journey_bookings.section_assignments'))
                ->columns(2)
                ->schema([
                    TextEntry::make('driver.name')->label(__('admin.journey_bookings.driver'))->placeholder('-'),
                    TextEntry::make('tourGuide.name')->label(__('admin.journey_bookings.tour_guide'))->placeholder('-'),
                    TextEntry::make('completedDriver.name')
                        ->label(__('admin.journey_bookings.driver'))
                        ->placeholder('-')
                        ->visible(fn (JourneyBooking $record): bool => $record->completed_driver_id !== null),
                ]),

            // Everything about money, behind its own permission.
            Section::make(__('admin.journey_bookings.section_financials'))
                ->columns(3)
                ->visible(fn (JourneyBooking $record): bool => (bool) auth('admin')->user()?->can('viewFinancials', $record))
                ->schema([
                    TextEntry::make('original_price_amount')
                        ->label(__('admin.journey_bookings.original_price'))
                        ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                        ->placeholder('-'),
                    TextEntry::make('final_price_amount')
                        ->label(__('admin.journey_bookings.final_price'))
                        ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                        ->placeholder('-'),
                    TextEntry::make('price_difference')
                        ->label(__('admin.journey_bookings.price_difference'))
                        ->state(fn (JourneyBooking $record): ?string => $record->price_difference)
                        ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                        ->placeholder('-'),
                    TextEntry::make('price_override_reason')
                        ->label(__('admin.journey_bookings.price_override_reason'))
                        ->placeholder('-')
                        ->columnSpan(2),
                    TextEntry::make('priceOverriddenBy.name')
                        ->label(__('admin.journey_bookings.price_overridden_by'))
                        ->placeholder('-'),

                    TextEntry::make('tour_guide_fee_amount')
                        ->label(__('admin.journey_bookings.tour_guide_fee'))
                        ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                        ->placeholder('-'),
                    TextEntry::make('tour_guide_payment_status')
                        ->label(__('admin.journey_bookings.tour_guide_payment_status'))
                        ->badge()
                        ->state(fn (JourneyBooking $record): string => $record->isTourGuidePaid()
                            ? __('admin.journey_bookings.tour_guide_paid')
                            : __('admin.journey_bookings.tour_guide_unpaid'))
                        ->color(fn (JourneyBooking $record): string => $record->isTourGuidePaid() ? 'success' : 'warning'),
                    TextEntry::make('tour_guide_paid_at')
                        ->label(__('admin.journey_bookings.tour_guide_paid_at'))
                        ->dateTime()
                        ->placeholder('-'),
                    TextEntry::make('tour_guide_payment_reference')
                        ->label(__('admin.journey_bookings.tour_guide_payment_reference'))
                        ->placeholder('-'),
                    TextEntry::make('tourGuidePaidBy.name')
                        ->label(__('admin.journey_bookings.tour_guide_paid_by'))
                        ->placeholder('-'),
                    TextEntry::make('driver_compensation')
                        ->label(__('admin.journey_bookings.driver_compensation_type'))
                        ->state(fn (JourneyBooking $record): string => match (true) {
                            $record->driver_compensation_type === null => '-',
                            $record->driver_compensation_percentage !== null => Money::format($record->driver_compensation_percentage).'%',
                            default => self::amount($record->driver_compensation_amount, $record),
                        }),
                    TextEntry::make('driver_compensation_earned_amount')
                        ->label(__('admin.journey_bookings.driver_compensation_earned'))
                        ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                        ->helperText(__('admin.journey_bookings.driver_compensation_pending'))
                        ->placeholder('-'),

                    TextEntry::make('customer_collection')
                        ->label(__('admin.journey_bookings.customer_collection'))
                        ->badge()
                        ->state(fn (JourneyBooking $record): string => $record->isCustomerCollected()
                            ? __('admin.journey_bookings.collection_recorded')
                            : __('admin.journey_bookings.collection_not_recorded'))
                        ->color(fn (JourneyBooking $record): string => $record->isCustomerCollected() ? 'success' : 'warning'),
                    TextEntry::make('collected_amount')
                        ->label(__('admin.journey_bookings.collected_amount'))
                        ->state(fn (JourneyBooking $record): string => self::amount($record->customerCollection?->amount, $record))
                        ->placeholder('-'),
                    TextEntry::make('outstanding_amount')
                        ->label(__('admin.journey_bookings.outstanding_amount'))
                        ->state(fn (JourneyBooking $record): string => self::amount($record->outstandingCustomerAmount(), $record)),

                    // A planning figure, labelled as one. It is not cash on
                    // hand, not collected revenue, and not the driver's
                    // settlement balance.
                    TextEntry::make('expected_margin')
                        ->label(__('admin.journey_bookings.expected_margin'))
                        ->state(fn (JourneyBooking $record): string => self::amount($record->expectedGrossMargin(), $record))
                        ->helperText(__('admin.journey_bookings.expected_margin_hint'))
                        ->columnSpanFull(),

                    TextEntry::make('cash_movement')
                        ->label(__('admin.journey_bookings.cash_movement'))
                        ->state(fn (JourneyBooking $record): HtmlString => self::cashMovement($record))
                        ->html()
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.journey_bookings.section_review_link'))
                ->columns(2)
                ->schema([
                    TextEntry::make('review_url')
                        ->label(__('admin.journey_bookings.review_url'))
                        ->state(fn (JourneyBooking $record): string => $record->reviewUrl())
                        ->copyable()
                        ->url(fn (JourneyBooking $record): string => $record->reviewUrl())
                        ->openUrlInNewTab(),
                    ImageEntry::make('review_qr')
                        ->label(__('admin.journey_bookings.review_qr'))
                        ->state(fn (JourneyBooking $record): string => ReviewQrCode::dataUri($record->reviewUrl()))
                        ->extraImgAttributes(['style' => 'width:180px;height:180px']),
                ])
                ->description(fn (JourneyBooking $record): string => match (true) {
                    $record->review_access_revoked_at !== null => __('admin.journey_bookings.review_revoked'),
                    ! $record->isConfirmed() => __('admin.journey_bookings.review_unavailable_until_confirmed'),
                    default => '',
                })
                ->visible(fn (JourneyBooking $record): bool => $record->allowsReviewAccess()),

            Section::make(__('admin.journey_bookings.section_trail'))
                ->columns(3)
                ->schema([
                    TextEntry::make('created_at')->label(__('admin.journey_bookings.submitted_at'))->dateTime(),
                    TextEntry::make('confirmed_at')->label(__('admin.journey_bookings.action_confirm'))->dateTime()->placeholder('-'),
                    TextEntry::make('completed_at')->label(__('admin.journey_bookings.action_complete'))->dateTime()->placeholder('-'),
                    TextEntry::make('cancelled_at')->label(__('admin.journey_bookings.action_cancel'))->dateTime()->placeholder('-'),
                    TextEntry::make('cancellation_reason')
                        ->label(__('admin.journey_bookings.cancellation_reason'))
                        ->placeholder('-')
                        ->columnSpan(2),
                    IconEntry::make('cancelled_with_free_notice')
                        ->label(__('admin.journey_bookings.cancellation_free_notice', ['hours' => JourneyBooking::FREE_CANCELLATION_NOTICE_HOURS]))
                        ->boolean()
                        ->visible(fn (JourneyBooking $record): bool => $record->cancelled_at !== null),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->label(__('admin.journey_bookings.reference'))
                    ->searchable()
                    ->copyable(),
                TextColumn::make('journey.title')
                    ->label(__('admin.journey_bookings.journey'))
                    ->limit(28)
                    ->toggleable(),
                TextColumn::make('customer_full_name')
                    ->label(__('admin.journey_bookings.customer_full_name'))
                    ->searchable(),
                TextColumn::make('travel_date')
                    ->label(__('admin.journey_bookings.travel_date'))
                    ->date()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.journey_bookings.status_pending'))
                    ->badge()
                    ->formatStateUsing(fn (JourneyBookingStatus $state): string => $state->label())
                    ->color(fn (JourneyBookingStatus $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('driver.name')
                    ->label(__('admin.journey_bookings.driver'))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('tourGuide.name')
                    ->label(__('admin.journey_bookings.tour_guide'))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('final_price_amount')
                    ->label(__('admin.journey_bookings.final_price'))
                    ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                    ->placeholder('-')
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
                IconColumn::make('tour_guide_paid_at')
                    ->label(__('admin.journey_bookings.tour_guide_payment_status'))
                    ->boolean()
                    ->toggleable()
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
                IconColumn::make('customer_collection_recorded')
                    ->label(__('admin.journey_bookings.customer_collection'))
                    ->boolean()
                    ->state(fn (JourneyBooking $record): bool => $record->isCustomerCollected())
                    ->toggleable()
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.journey_bookings.status_pending'))
                    ->options(JourneyBookingStatus::options()),
                SelectFilter::make('driver_id')
                    ->label(__('admin.journey_bookings.driver'))
                    ->options(fn (): array => Driver::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
                SelectFilter::make('tour_guide_id')
                    ->label(__('admin.journey_bookings.tour_guide'))
                    ->options(fn (): array => TourGuide::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable(),
                Filter::make('awaiting_guide_payment')
                    ->label(__('admin.journey_bookings.tour_guide_unpaid'))
                    ->query(fn (Builder $query): Builder => $query->awaitingGuidePayment())
                    ->visible(fn (): bool => (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                JourneyBookingActions::confirm(),
                JourneyBookingActions::complete(),
                JourneyBookingActions::recordCollection(),
            ])
            ->defaultSort('travel_date', 'desc');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['journey', 'driver', 'tourGuide', 'customerCollection'])
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJourneyBookings::route('/'),
            'create' => CreateJourneyBookingPage::route('/create'),
            'view' => ViewJourneyBooking::route('/{record}'),
        ];
    }

    /**
     * An amount as money, or a dash. Formatted the way every other
     * financial screen in the dashboard formats one — the business books in
     * a single currency, so a figure here reads the same as a figure on a
     * driver's statement.
     */
    private static function amount(int|float|string|null $value, JourneyBooking $booking): string
    {
        return $value === null ? '-' : Money::formatWithCurrency($value);
    }

    /**
     * The chronological story of the money on this booking: what the
     * company paid out, what the driver took in, and when. Built from the
     * records themselves rather than from the booking's own flags, so a
     * line appears only where there is something that actually happened.
     */
    private static function cashMovement(JourneyBooking $booking): HtmlString
    {
        $entries = [];

        if ($booking->isTourGuidePaid()) {
            $entries[] = [
                'at' => $booking->tour_guide_paid_at,
                'label' => __('admin.journey_bookings.movement_guide_payment'),
                'amount' => '-'.self::amount($booking->tour_guide_paid_amount, $booking),
                'who' => $booking->tourGuidePaidBy?->name,
            ];
        }

        $collection = $booking->customerCollection;

        if ($collection !== null) {
            $entries[] = [
                'at' => $collection->collected_at,
                'label' => __('admin.journey_bookings.movement_customer_collection'),
                'amount' => '+'.self::amount($collection->amount, $booking),
                'who' => $collection->recordedBy?->name ?? $collection->driver?->name,
            ];
        }

        if ($entries === []) {
            return new HtmlString('<p class="text-sm">'.e(__('admin.journey_bookings.cash_movement_empty')).'</p>');
        }

        usort($entries, fn (array $left, array $right): int => $left['at'] <=> $right['at']);

        $rows = array_map(
            fn (array $entry): string => '<li class="text-sm">'
                .e($entry['at']?->format('Y-m-d H:i') ?? '')
                .' — '.e($entry['label'])
                .' — '.e($entry['amount'])
                .($entry['who'] === null ? '' : ' — '.e($entry['who']))
                .'</li>',
            $entries,
        );

        return new HtmlString('<ul class="space-y-1">'.implode('', $rows).'</ul>');
    }
}
