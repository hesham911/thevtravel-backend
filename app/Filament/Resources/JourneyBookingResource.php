<?php

namespace App\Filament\Resources;

use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Filament\Resources\JourneyBookingResource\Actions\JourneyBookingActions;
use App\Filament\Resources\JourneyBookingResource\Pages\CreateJourneyBooking as CreateJourneyBookingPage;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\JourneyBookingResource\Pages\ViewJourneyBooking;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyExtras;
use App\Support\Journeys\ReviewQrCode;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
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
use Illuminate\Support\Carbon;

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
        return $schema->columns(1)->components([
            Section::make(__('admin.journey_bookings.section_travel'))
                // Journey, date and headcount on one row; the children's ages
                // below them, several to a row rather than one per line.
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    Select::make('journey_id')
                        ->label(__('admin.journey_bookings.journey'))
                        ->options(fn (): array => Journey::query()
                            ->published()
                            ->orderBy('slug')
                            ->pluck('slug', 'id')
                            ->all())
                        ->searchable()
                        ->live()
                        ->required(),
                    // Any number of extras, exactly as the customer sees
                    // them on the public booking form. The charge for each
                    // is the journey's own, so the figure beside the name is
                    // there to be read out over the telephone.
                    Select::make('selected_options')
                        ->label(__('journey_setup.optional_extras'))
                        ->multiple()
                        ->options(function (Get $get): array {
                            $journey = Journey::find($get('journey_id'));

                            return $journey === null ? [] : collect(app(JourneyExtras::class)->publicOptions($journey))
                                ->where('available', true)
                                ->mapWithKeys(fn (array $option): array => [
                                    $option['key'] => $option['label'].' — '.Money::formatWithCurrency($option['price']),
                                ])
                                ->all();
                        })
                        ->required(fn (Get $get): bool => (bool) Journey::find($get('journey_id'))?->option_required)
                        ->visible(fn (Get $get): bool => filled(Journey::find($get('journey_id'))?->booking_options)),
                    DatePicker::make('travel_date')
                        ->label(__('admin.journey_bookings.travel_date'))
                        ->required()
                        ->minDate(now()->startOfDay()),
                    // The customer's choice, asked for explicitly. An
                    // administrator taking a booking over the phone has to
                    // ask whether the party will share transportation, the
                    // same question the website asks — the party size does
                    // not answer it, and the creating action refuses a
                    // mismatch rather than reclassifying.
                    Select::make('booking_type')
                        ->label(__('admin.journey_pricing.field_booking_type'))
                        ->options(self::bookingTypeOptions())
                        ->native(false)
                        ->required()
                        ->live(),
                    TextInput::make('adults_count')
                        ->label(__('admin.journey_bookings.adults_count'))
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->maxValue(JourneyBookingType::Group->maxRequestTravelers())
                        ->default(2),
                    Repeater::make('children')
                        ->label(__('admin.journey_bookings.children_ages'))
                        ->schema([
                            TextInput::make('age')
                                ->label(__('admin.journey_bookings.children_ages'))
                                // The repeater's own label already says what
                                // these numbers are; repeating it on every row
                                // made four ages four labelled fields.
                                ->hiddenLabel()
                                ->numeric()
                                ->required()
                                ->minValue(0)
                                ->maxValue(17),
                        ])
                        ->grid(['default' => 2, 'sm' => 3, 'lg' => 4])
                        ->addActionLabel(__('admin.journey_bookings.children_count'))
                        ->default([])
                        ->maxItems(JourneyBookingType::Group->maxRequestTravelers() - 1)
                        ->columnSpanFull(),

                    // The party rule, stated on the form rather than only
                    // enforced at submission: a Private booking is 1–3 and a
                    // Larger Group parties are requests for manual pricing.
                    Placeholder::make('party_size_rule')
                        ->hiddenLabel()
                        ->content(function (Get $get): string {
                            $type = JourneyBookingType::tryFrom((string) $get('booking_type'));

                            if ($type === null) {
                                return '';
                            }

                            $travelers = (int) $get('adults_count') + count($get('children') ?? []);

                            return __('admin.journey_pricing.error_party_size_out_of_range', [
                                'type' => $type->label(),
                                'travelers' => $travelers,
                                'min' => $type->minTravelers(),
                                'max' => $type->maxRequestTravelers(),
                            ]);
                        })
                        ->visible(function (Get $get): bool {
                            $type = JourneyBookingType::tryFrom((string) $get('booking_type'));

                            return $type !== null
                                && ! $type->acceptsRequest((int) $get('adults_count') + count($get('children') ?? []));
                        })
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
                    // Four rows each, not two: these hold a paragraph, and a
                    // two-line box made the editor scroll inside the field.
                    Textarea::make('notes')
                        ->label(__('admin.journey_bookings.customer_notes'))
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                    Textarea::make('admin_notes')
                        ->label(__('admin.journey_bookings.admin_notes'))
                        ->rows(4)
                        ->maxLength(2000)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    /**
     * What each booking type promises the customer, under its own option.
     *
     * Shared transportation is named in the option itself, not left to the
     * terms: a Group customer is agreeing to travel with other bookings, and
     * an administrator reading this out on the phone should have the words in
     * front of them.
     *
     * @return array<string, string>
     */
    private static function bookingTypeOptions(): array
    {
        $options = [];

        foreach (JourneyBookingType::cases() as $type) {
            $options[$type->value] = $type->label()
                .' ('.$type->minTravelers().'–'.$type->maxRequestTravelers().')';
        }

        return $options;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->extraAttributes(['class' => 'thevtravel-details'])
            ->components([
                Section::make(__('admin.view_tabs.booking_summary'))
                    ->columns(2)
                    ->schema([
                        TextEntry::make('reference')->extraAttributes(['dir' => 'ltr'])->label(__('admin.journey_bookings.reference'))->copyable(),
                        TextEntry::make('status')->extraAttributes(['dir' => 'auto'])
                            ->label(__('admin.journey_bookings.booking_status'))
                            ->badge()
                            ->formatStateUsing(fn (JourneyBookingStatus $state): string => $state->label())
                            ->color(fn (JourneyBookingStatus $state): string => $state->color()),
                    ]),

                Tabs::make(__('admin.view_tabs.details'))
                    ->id('journey-booking-details')
                    ->contained(false)
                    ->scrollable(false)
                    ->persistTabInQueryString('details-tab')
                    ->tabs([
                        Tab::make(__('admin.view_tabs.overview'))
                            ->key('overview')
                            ->schema([
                                Section::make(__('admin.journey_bookings.section_travel'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('source')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.source'))
                                            ->formatStateUsing(fn (string $state): string => __('admin.journey_bookings.source_'.$state)),
                                        TextEntry::make('journey.title')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.journey')),
                                        TextEntry::make('travel_date')->extraAttributes(['dir' => 'ltr'])->label(__('admin.journey_bookings.travel_date'))->date('Y-m-d'),
                                        TextEntry::make('requested_travel_date')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.requested_travel_date'))
                                            ->date('Y-m-d')
                                            // Only worth showing once it differs: what the
                                            // customer first asked for stays answerable.
                                            ->visible(fn (JourneyBooking $record): bool => ! $record->requested_travel_date->equalTo($record->travel_date)),
                                        // Every extra this booking was sold,
                                        // read from its own snapshot and never
                                        // from the journey's current list.
                                        TextEntry::make('selected_options')->label(__('journey_setup.optional_extras'))->state(function (JourneyBooking $record): ?string {
                                            $selected = collect($record->original_price_breakdown['cost_model']['costs_egp']['additional_expenses'] ?? [])
                                                ->where('selected_option', true)
                                                ->map(fn (array $extra): string => $extra['label'][app()->getLocale()] ?? $extra['label']['en'] ?? (string) $extra['key']);

                                            if ($selected->isNotEmpty()) {
                                                return $selected->join('، ');
                                            }

                                            return collect($record->original_price_breakdown['selected_options'] ?? [])->join('، ')
                                                ?: ($record->original_price_breakdown['selected_option'] ?? null);
                                        })->placeholder('-'),
                                        TextEntry::make('adults_count')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.adults_count')),
                                        TextEntry::make('children_count')->label(__('admin.journey_bookings.children_count')),
                                        TextEntry::make('children_ages')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.children_ages'))
                                            ->state(fn (JourneyBooking $record): string => $record->children
                                                ->map(fn (JourneyBookingChild $child): string => (string) $child->age)
                                                ->implode(', '))
                                            ->placeholder('-'),

                                        // What was sold, as sold. Null on a
                                        // booking taken before the choice
                                        // existed, which is a true fact
                                        // about it rather than missing data.
                                        TextEntry::make('booking_type')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_pricing.preview_type'))
                                            ->badge()
                                            ->formatStateUsing(fn (JourneyBookingType $state): string => $state->label())
                                            ->color(fn (JourneyBookingType $state): string => $state->color())
                                            ->placeholder('-'),
                                        TextEntry::make('traveler_count')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_pricing.preview_travellers'))
                                            ->placeholder('-'),
                                        TextEntry::make('vehicle_category')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_pricing.preview_vehicle'))
                                            ->formatStateUsing(fn (VehicleCategory $state): string => $state->label())
                                            ->placeholder('-'),

                                        // The merged departure, when there is
                                        // one. A link rather than a copy of
                                        // its figures: the departure's own
                                        // screen is where its economics live.
                                        TextEntry::make('departure.reference')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_departures.model_label'))
                                            ->url(fn (JourneyBooking $record): ?string => $record->journey_departure_id === null
                                            ? null
                                            : JourneyDepartureResource::getUrl('view', ['record' => $record->journey_departure_id]))
                                            ->color('primary')
                                            ->visible(fn (JourneyBooking $record): bool => $record->isAssignedToDeparture()),
                                    ]),
                            ]),
                        Tab::make(__('admin.view_tabs.people'))
                            ->key('people')
                            ->schema([
                                Section::make(__('admin.journey_bookings.section_customer'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('customer_full_name')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.customer_full_name')),
                                        TextEntry::make('customer_phone_e164')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.customer_phone'))
                                            ->url(fn (JourneyBooking $record): string => $record->whatsapp_url)
                                            ->openUrlInNewTab(),
                                        TextEntry::make('customer_email')->extraAttributes(['dir' => 'ltr'])->label(__('admin.journey_bookings.customer_email'))->placeholder('-'),
                                        TextEntry::make('customer_notes')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.customer_notes'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                        TextEntry::make('admin_notes')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.admin_notes'))
                                            ->placeholder('-')
                                            ->columnSpanFull(),
                                    ]),

                                Section::make(__('admin.journey_bookings.section_assignments'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('driver.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.driver'))->placeholder('-'),
                                        TextEntry::make('tourGuide.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.tour_guide'))->placeholder('-'),
                                        TextEntry::make('completedDriver.name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.completed_driver'))
                                            ->placeholder('-')
                                            ->visible(fn (JourneyBooking $record): bool => $record->completed_driver_id !== null && $record->completed_driver_id !== $record->driver_id),
                                    ]),

                                // Everything about money, behind its own permission.
                            ]),
                        Tab::make(__('admin.view_tabs.financials'))
                            ->key('financials')
                            ->visible(fn (JourneyBooking $record): bool => (bool) auth('admin')->user()?->can('viewFinancials', $record))
                            ->schema([
                                Section::make(__('admin.journey_bookings.section_financials'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->visible(fn (JourneyBooking $record): bool => (bool) auth('admin')->user()?->can('viewFinancials', $record))
                                    ->schema([
                                        TextEntry::make('original_price_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.original_price'))
                                            ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                                            ->placeholder('-'),
                                        TextEntry::make('final_price_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.final_price'))
                                            ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                                            ->placeholder('-'),
                                        TextEntry::make('price_difference')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.price_difference'))
                                            ->state(fn (JourneyBooking $record): ?string => $record->price_difference)
                                            ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                                            ->placeholder('-'),
                                        TextEntry::make('price_override_reason')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.price_override_reason'))
                                            ->placeholder('-')
                                            ->columnSpan(['sm' => 2]),
                                        TextEntry::make('priceOverriddenBy.name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.price_overridden_by'))
                                            ->placeholder('-'),

                                        // ── How this price was arrived at ──
                                        // Read from the booking's own frozen
                                        // snapshot, never recalculated. This
                                        // is what makes a later change to a
                                        // cost or the exchange rate provably
                                        // unable to touch it.
                                        TextEntry::make('egp_per_usd_used')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_pricing.field_egp_per_usd'))
                                            ->formatStateUsing(fn (?string $state): string => Egp::format($state))
                                            ->visible(fn (JourneyBooking $record): bool => $record->usesCostBasedPricing()),
                                        TextEntry::make('markup_percentage_used')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_pricing.preview_markup'))
                                            ->formatStateUsing(fn (?string $state): string => Money::format($state).'%')
                                            ->visible(fn (JourneyBooking $record): bool => $record->usesCostBasedPricing()),
                                        TextEntry::make('operating_cost_egp')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_pricing.preview_cost_egp'))
                                            ->formatStateUsing(fn (?string $state): string => Egp::format($state))
                                            ->visible(fn (JourneyBooking $record): bool => $record->usesCostBasedPricing()),
                                        TextEntry::make('operating_cost_usd')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_pricing.preview_cost_usd'))
                                            ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                                            ->visible(fn (JourneyBooking $record): bool => $record->usesCostBasedPricing()),
                                        TextEntry::make('cost_model_profit')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_pricing.preview_profit'))
                                            ->state(fn (JourneyBooking $record): string => Money::subtract(
                                                $record->payablePrice(),
                                                $record->operating_cost_usd,
                                            ))
                                            ->formatStateUsing(fn (string $state, JourneyBooking $record): string => self::amount($state, $record))
                                            ->color(fn (JourneyBooking $record): string => Money::isNegative(Money::subtract(
                                                $record->payablePrice(),
                                                $record->operating_cost_usd,
                                            )) ? 'danger' : 'success')
                                            ->weight('bold')
                                            ->visible(fn (JourneyBooking $record): bool => $record->usesCostBasedPricing()),
                                        // Said plainly rather than left as a
                                        // row of dashes: a booking from before
                                        // the cost model has no breakdown, and
                                        // that is not a fault to investigate.
                                        TextEntry::make('legacy_pricing_notice')
                                            ->hiddenLabel()
                                            ->color('warning')
                                            ->state(fn (): string => __('admin.journey_pricing.legacy_pricing_notice'))
                                            ->visible(fn (JourneyBooking $record): bool => ! $record->usesCostBasedPricing())
                                            ->columnSpanFull(),

                                        TextEntry::make('tour_guide_fee_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.tour_guide_fee'))
                                            ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                                            ->placeholder('-'),
                                        TextEntry::make('tour_guide_payment_status')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.tour_guide_payment_status'))
                                            ->badge()
                                            ->state(fn (JourneyBooking $record): string => $record->isTourGuidePaid()
                                                ? __('admin.journey_bookings.tour_guide_paid')
                                                : __('admin.journey_bookings.tour_guide_unpaid'))
                                            ->color(fn (JourneyBooking $record): string => $record->isTourGuidePaid() ? 'success' : 'warning'),
                                        TextEntry::make('tour_guide_paid_at')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.tour_guide_paid_at'))
                                            ->dateTime('Y-m-d H:i')
                                            ->placeholder('-'),
                                        TextEntry::make('tour_guide_payment_reference')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.tour_guide_payment_reference'))
                                            ->placeholder('-'),
                                        TextEntry::make('tourGuidePaidBy.name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.tour_guide_paid_by'))
                                            ->placeholder('-'),
                                        TextEntry::make('driver_compensation')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.driver_compensation_type'))
                                            ->state(fn (JourneyBooking $record): string => match (true) {
                                                $record->driver_compensation_type === null => '-',
                                                $record->driver_compensation_percentage !== null => Money::format($record->driver_compensation_percentage).'%',
                                                default => self::amount($record->driver_compensation_amount, $record),
                                            }),
                                        TextEntry::make('driver_compensation_earned_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.driver_compensation_earned'))
                                            ->formatStateUsing(fn (?string $state, JourneyBooking $record): string => self::amount($state, $record))
                                            ->helperText(__('admin.journey_bookings.driver_compensation_pending'))
                                            ->placeholder('-'),

                                        TextEntry::make('customer_collection')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.customer_collection'))
                                            ->badge()
                                            ->state(fn (JourneyBooking $record): string => $record->isCustomerCollected()
                                                ? __('admin.journey_bookings.collection_recorded')
                                                : __('admin.journey_bookings.collection_not_recorded'))
                                            ->color(fn (JourneyBooking $record): string => $record->isCustomerCollected() ? 'success' : 'warning'),
                                        TextEntry::make('collected_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.collected_amount'))
                                            ->state(fn (JourneyBooking $record): string => self::amount($record->customerCollection?->amount, $record))
                                            ->placeholder('-'),
                                        TextEntry::make('outstanding_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.outstanding_amount'))
                                            ->state(fn (JourneyBooking $record): string => self::amount($record->outstandingCustomerAmount(), $record)),

                                        // A planning figure, labelled as one. It is not cash on
                                        // hand, not collected revenue, and not the driver's
                                        // settlement balance.
                                        TextEntry::make('expected_margin')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.expected_margin'))
                                            ->state(fn (JourneyBooking $record): string => self::amount($record->expectedGrossMargin(), $record))
                                            ->helperText(__('admin.journey_bookings.expected_margin_hint'))
                                            ->columnSpanFull(),

                                        RepeatableEntry::make('cash_movement')
                                            ->label(__('admin.journey_bookings.cash_movement'))
                                            ->state(fn (JourneyBooking $record): array => self::cashMovement($record))
                                            ->placeholder(__('admin.journey_bookings.cash_movement_empty'))
                                            ->columns(['sm' => 2, 'xl' => 4])
                                            ->schema([
                                                TextEntry::make('at')->label(__('admin.journey_bookings.activity_at'))->dateTime('Y-m-d H:i')->extraAttributes(['dir' => 'ltr']),
                                                TextEntry::make('label')->label(__('admin.journey_bookings.activity_type')),
                                                TextEntry::make('amount')->label(__('admin.journey_bookings.activity_amount'))->extraAttributes(['dir' => 'ltr'])->weight('semibold'),
                                                TextEntry::make('who')->label(__('admin.transportation_finance.field_recorded_by'))->placeholder('-'),
                                            ])
                                            ->columnSpanFull(),
                                    ]),
                            ]),
                        Tab::make(__('admin.view_tabs.review_qr'))
                            ->key('review_qr')
                            ->visible(fn (JourneyBooking $record): bool => $record->allowsReviewAccess())
                            ->schema([
                                Section::make(__('admin.journey_bookings.section_review_link'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('review_url')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.review_url'))
                                            ->columnSpan(['sm' => 1, 'xl' => 2])
                                            ->state(fn (JourneyBooking $record): string => $record->reviewUrl())
                                            ->copyable()
                                            ->url(fn (JourneyBooking $record): string => $record->reviewUrl())
                                            ->openUrlInNewTab(),
                                        ImageEntry::make('review_qr')
                                            ->label(__('admin.journey_bookings.review_qr'))
                                            ->state(fn (JourneyBooking $record): string => ReviewQrCode::dataUri($record->reviewUrl()))
                                            ->imageWidth(160)
                                            ->imageHeight(160)
                                            ->extraImgAttributes(['alt' => __('admin.journey_bookings.review_qr')]),
                                    ])
                                    ->description(fn (JourneyBooking $record): string => match (true) {
                                        $record->review_access_revoked_at !== null => __('admin.journey_bookings.review_revoked'),
                                        ! $record->isConfirmed() => __('admin.journey_bookings.review_unavailable_until_confirmed'),
                                        default => '',
                                    })
                                    ->visible(fn (JourneyBooking $record): bool => $record->allowsReviewAccess()),
                            ]),
                        Tab::make(__('admin.view_tabs.history'))
                            ->key('history')
                            ->schema([
                                Section::make(__('admin.journey_bookings.section_trail'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('created_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.journey_bookings.submitted_at'))->dateTime('Y-m-d H:i'),
                                        TextEntry::make('confirmed_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_confirmed_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                                        TextEntry::make('completed_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_completed_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                                        TextEntry::make('cancelled_at')->extraAttributes(['dir' => 'ltr'])->label(__('admin.transportation.field_cancelled_at'))->dateTime('Y-m-d H:i')->placeholder('-'),
                                        TextEntry::make('cancellation_reason')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.cancellation_reason'))
                                            ->placeholder('-')
                                            ->columnSpan(['sm' => 2]),
                                        IconEntry::make('cancelled_with_free_notice')
                                            ->label(__('admin.journey_bookings.cancellation_free_notice', ['hours' => JourneyBooking::FREE_CANCELLATION_NOTICE_HOURS]))
                                            ->boolean()
                                            ->visible(fn (JourneyBooking $record): bool => $record->cancelled_at !== null),
                                    ]),
                            ]),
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
            // Newest request first, which is the order a queue is
            // worked: `travel_date` sorted the list by WHEN THE TRIP IS,
            // so a booking taken this morning for next spring sat below
            // months of older ones. Filament appends the primary key in the
            // same direction, so two bookings taken in the same second keep
            // a stable order; `travel_date` stays a sortable column.
            ->defaultSort('created_at', 'desc');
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
     *
     * @return array<int, array{at: Carbon|null, label: string, amount: string, who: string|null}>
     */
    private static function cashMovement(JourneyBooking $booking): array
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

        usort($entries, fn (array $left, array $right): int => $left['at'] <=> $right['at']);

        return $entries;
    }
}
