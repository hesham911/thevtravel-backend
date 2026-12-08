<?php

namespace App\Filament\Resources;

use App\DTOs\Journeys\JourneyPriceQuote;
use App\Enums\Journeys\JourneyBookingStatus;
use App\Enums\Journeys\JourneyBookingType;
use App\Enums\Journeys\VehicleCategory;
use App\Exceptions\Journeys\JourneyBookingException;
use App\Filament\Resources\JourneyBookingResource\Actions\JourneyBookingActions;
use App\Filament\Resources\JourneyBookingResource\Pages\CreateJourneyBooking as CreateJourneyBookingPage;
use App\Filament\Resources\JourneyBookingResource\Pages\ListJourneyBookings;
use App\Filament\Resources\JourneyBookingResource\Pages\ViewJourneyBooking;
use App\Models\Driver;
use App\Models\Journey;
use App\Models\JourneyBooking;
use App\Models\JourneyBookingChild;
use App\Models\TourGuide;
use App\Services\Journeys\JourneyBookingPricing;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyDashboardFinancials;
use App\Services\Journeys\JourneyExtras;
use App\Services\Journeys\JourneyOperationalQueries;
use App\Support\Journeys\JourneyBusinessDate;
use App\Support\Journeys\JourneyLabel;
use App\Support\Journeys\ReviewQrCode;
use App\Support\Localization\LocalizedText;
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
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Carbon;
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

    protected static ?int $navigationSort = 2;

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
        return __('operations.navigation_journeys');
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
                        // The journey's title, not its slug. An
                        // administrator taking a booking by telephone was
                        // being asked to recognise a URL.
                        ->options(fn (): array => JourneyLabel::options())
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
                        ->visible(fn (Get $get): bool => filled(Journey::find($get('journey_id'))?->booking_options))
                        ->live(),
                    DatePicker::make('travel_date')
                        ->label(__('admin.journey_bookings.travel_date'))
                        ->required()
                        ->minDate(JourneyBusinessDate::today()->toDateString())
                        // Live, like every other input the quotation panel
                        // below reads: a price that lags a keystroke behind
                        // the form is worse than no price.
                        ->live(),
                    // The customer's choice, asked for explicitly. An
                    // administrator taking a booking over the phone has to
                    // ask whether the party will share transportation, the
                    // same question the website asks — the party size does
                    // not answer it, and the creating action refuses a
                    // mismatch rather than reclassifying.
                    Select::make('booking_type')
                        ->label(__('admin.journey_pricing.field_booking_type'))
                        ->options(self::bookingTypeOptions())
                        ->helperText(fn (): string => self::bookingTypeHelper())
                        ->native(false)
                        ->required()
                        ->live(),
                    TextInput::make('adults_count')
                        ->label(__('admin.journey_bookings.adults_count'))
                        ->numeric()
                        ->required()
                        ->minValue(1)
                        ->maxValue(JourneyBookingType::Group->maxRequestTravelers())
                        ->default(2)
                        ->live(onBlur: true),
                    Repeater::make('children')
                        ->label(__('admin.journey_bookings.children_ages'))
                        ->schema([
                            TextInput::make('age')
                                ->label(__('admin.journey_bookings.children_ages'))
                                ->live(onBlur: true)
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
                        ->live()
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

            self::quotationSection(),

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
     * What this booking will cost, before it is saved.
     *
     * The audit's finding was blunt: the price appeared only after the
     * record was created. An administrator taking a booking on the
     * telephone had no figure to read out, so the only way to answer "how
     * much?" was to save a booking and look at it — which is a commercial
     * record, created to answer a question.
     *
     * Three rules hold this together.
     *
     * It calls the SAME service the creating action calls, with the same
     * arguments, so the figure on the screen and the figure that is stored
     * are the same calculation rather than two that agree today. There is
     * no pricing arithmetic in this file at all: see
     * JourneyBookingPricing::quote() and CreateJourneyBooking::handle().
     *
     * Nothing here is ever stored. No total from this screen reaches the
     * database — the action recalculates from scratch and ignores anything
     * a browser sends — so this panel cannot become a second authority on
     * price.
     *
     * An unavailable price is said, not invented. A journey that cannot be
     * quoted produces the service's own refusal, in the owner's words, and
     * a journey with no price at all says so. Neither is shown as zero: a
     * zero is a free journey, and a free journey is a loss nobody agreed
     * to.
     *
     * What it shows is the customer's side only — their fares, their
     * extras, their total. The operating costs, the markup and the profit
     * are the company's, they are behind
     * `journey_bookings.view_financials` everywhere else, and they are not
     * needed to quote a customer.
     */
    private static function quotationSection(): Section
    {
        return Section::make(__('admin.journey_bookings.section_quotation'))
            ->description(__('admin.journey_bookings.section_quotation_description'))
            ->icon(Heroicon::OutlinedCalculator)
            ->columnSpanFull()
            ->schema([
                Placeholder::make('live_quotation')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->content(fn (Get $get): HtmlString => new HtmlString(
                        view('filament.journeys.booking-quotation', self::quotationData($get))->render()
                    )),
            ]);
    }

    /**
     * The quote for the form's current state, or the reason there isn't one.
     *
     * @return array{state: string, reason: string|null, summary: array<string, string>, quote: JourneyPriceQuote|null, extras: array<string, string>}
     */
    private static function quotationData(Get $get): array
    {
        $empty = ['reason' => null, 'summary' => [], 'quote' => null, 'extras' => []];

        $journey = Journey::find($get('journey_id'));
        $type = JourneyBookingType::tryFrom((string) $get('booking_type'));
        $adults = (int) $get('adults_count');
        $children = array_values(array_filter(
            is_array($get('children')) ? $get('children') : [],
            fn (mixed $child): bool => is_array($child) && filled($child['age'] ?? null),
        ));
        $travelDate = $get('travel_date');

        // Deliberately not an error. Until the four inputs a quote needs
        // are present there is nothing to refuse, and a form that opens on
        // a red warning teaches the operator to ignore it.
        if ($journey === null || $type === null || $adults < 1 || blank($travelDate)) {
            return ['state' => 'incomplete', ...$empty];
        }

        $selected = $get('selected_options');
        $selected = is_array($selected) ? array_values($selected) : (filled($selected) ? [$selected] : []);

        $summary = [
            __('admin.journey_bookings.journey') => JourneyLabel::for($journey),
            __('admin.journey_pricing.field_booking_type') => $type->label(),
            __('admin.journey_bookings.travel_date') => Carbon::parse($travelDate)->translatedFormat('M j, Y'),
            __('admin.journey_bookings.party') => __('admin.journey_bookings.party_composition', [
                'adults' => $adults,
                'children' => count($children),
                'travellers' => $adults + count($children),
            ]),
        ];

        $extras = [];

        foreach (app(JourneyExtras::class)->publicOptions($journey) as $option) {
            if (in_array($option['key'], $selected, true)) {
                $extras[$option['key']] = $option['label'];
            }
        }

        try {
            $quote = app(JourneyBookingPricing::class)->quote(
                $journey,
                Carbon::parse($travelDate),
                $adults,
                $children,
                $type,
                $selected,
            );
        } catch (JourneyBookingException $exception) {
            // The service's own words. It names the party rule it refused,
            // the cost the journey is missing or the rate that is not
            // configured — which is the answer the operator needs, and is
            // not something this screen should paraphrase.
            return ['state' => 'refused', ...$empty, 'reason' => $exception->getMessage(), 'summary' => $summary, 'extras' => $extras];
        }

        return [
            // A journey with no price is not a journey priced at nothing.
            'state' => $quote->isPriceOnRequest() ? 'on_request' : 'quoted',
            'reason' => null,
            'summary' => $summary,
            'quote' => $quote,
            'extras' => $extras,
        ];
    }

    /**
     * What each booking type promises the customer, under its own option.
     *
     * Shared transportation is named in the option itself, not left to the
     * terms: a Group customer is agreeing to travel with other bookings, and
     * an administrator reading this out on the phone should have the words in
     * front of them.
     *
     * The numbers in brackets used to be `minTravelers()–maxRequestTravelers()`,
     * which rendered "Group (4–255)". 255 is not a commercial limit of any
     * kind: it is how large a number the request's party columns can hold.
     * Offering it as the size of a group told the administrator something
     * untrue about the business in the one place they decide what the
     * customer is buying.
     *
     * There is no single honest number to put in its place, so the option
     * states only the bound that IS a promise — Private is 1 to 3, Group
     * starts at 4 — and the field's helper text explains where pricing
     * stops being automatic. See bookingTypeHelper(). None of the three
     * ceilings has been changed, and the vehicle capacity has NOT been
     * written into the backend maximum.
     *
     * @return array<string, string>
     */
    private static function bookingTypeOptions(): array
    {
        $options = [];

        foreach (JourneyBookingType::cases() as $type) {
            $options[$type->value] = $type === JourneyBookingType::Private
                ? __('admin.journey_bookings.booking_type_private_option', [
                    'label' => $type->label(),
                    'min' => $type->minTravelers(),
                    'max' => $type->maxTravelers(),
                ])
                : __('admin.journey_bookings.booking_type_group_option', [
                    'label' => $type->label(),
                    'min' => $type->minTravelers(),
                ]);
        }

        return $options;
    }

    /**
     * Where automatic pricing stops, and what happens past it.
     *
     * Three different limits govern a party size, and conflating them is
     * what produced "Group (4–255)":
     *
     *   JourneyCostPricing::AUTO_PRICED_MAX_PARTY  priced automatically
     *   config('journeys.party.group_max')         the fleet's own ceiling
     *   maxRequestTravelers()                      what the columns store
     *
     * All three are stated, in the owner's words, on the one field where the
     * decision is made.
     */
    private static function bookingTypeHelper(): string
    {
        return __('admin.journey_bookings.booking_type_helper', [
            'auto' => JourneyCostPricing::AUTO_PRICED_MAX_PARTY,
            'fleet' => JourneyBookingType::Group->maxTravelers(),
        ]);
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
                                        TextEntry::make('journey.title')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.journey'))
                                            ->state(fn (JourneyBooking $record): ?string => $record->journey === null ? null : JourneyLabel::for($record->journey))
                                            ->placeholder('-'),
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
                                                return LocalizedText::list($selected);
                                            }

                                            return LocalizedText::list($record->original_price_breakdown['selected_options'] ?? [])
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
                                        // Derived from the two counts beside
                                        // it, never stored: a stored sum can
                                        // only ever disagree with them.
                                        TextEntry::make('total_travellers')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_pricing.preview_travellers'))
                                            ->state(fn (JourneyBooking $record): int => $record->total_travellers)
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

                                // Who is actually running this journey is a fact
                                // about the departure, which may be carrying
                                // other bookings too. Shown here read-only, and
                                // assigned from the departure screen, so one
                                // operation cannot end up with two drivers.
                                Section::make(__('admin.journey_bookings.section_assignments'))
                                    ->columns(['sm' => 2, 'xl' => 3])
                                    ->schema([
                                        TextEntry::make('departure.driver.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.driver'))->placeholder('-'),
                                        TextEntry::make('departure.tourGuide.name')->extraAttributes(['dir' => 'auto'])->label(__('admin.journey_bookings.tour_guide'))->placeholder('-'),
                                        TextEntry::make('departure.completedDriver.name')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.completed_driver'))
                                            ->placeholder('-')
                                            ->visible(fn (JourneyBooking $record): bool => $record->departure?->completed_driver_id !== null
                                                && $record->departure->completed_driver_id !== $record->departure->driver_id),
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

                                        // The guide's fee and the driver's fee are the
                                        // DEPARTURE's obligations: one of each covers every
                                        // booking on board. They are shown on the departure
                                        // screen, not repeated here, because a figure repeated
                                        // per booking reads as a debt owed several times.
                                        // Three states, not two: a deposit is
                                        // neither "paid" nor "nothing
                                        // received", and a screen that can
                                        // only say yes or no forces an
                                        // administrator to open the ledger
                                        // to find out which.
                                        TextEntry::make('customer_collection')->extraAttributes(['dir' => 'auto'])
                                            ->label(__('admin.journey_bookings.customer_collection'))
                                            ->badge()
                                            ->state(fn (JourneyBooking $record): string => $record->collectionStatus()->label())
                                            ->color(fn (JourneyBooking $record): string => $record->collectionStatus()->color()),
                                        TextEntry::make('collected_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.collected_amount'))
                                            // The sum of every payment
                                            // received, however many there
                                            // were and whoever took them.
                                            ->state(fn (JourneyBooking $record): string => self::amount($record->collectedAmount(), $record))
                                            ->placeholder('-'),
                                        TextEntry::make('outstanding_amount')->extraAttributes(['dir' => 'ltr'])
                                            ->label(__('admin.journey_bookings.outstanding_amount'))
                                            ->state(fn (JourneyBooking $record): string => self::amount($record->outstandingCustomerAmount(), $record)),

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
                    ->state(fn (JourneyBooking $record): string => $record->journey === null
                        ? '-'
                        : JourneyLabel::for($record->journey))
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
                    // F10. Both this header and the filter below read
                    // "Pending" — `status_pending` is the label of ONE
                    // status, and it was being used to name the column of
                    // all of them, in English and in Arabic. A column of
                    // statuses looked like a column about pending
                    // bookings.
                    ->label(__('admin.journey_bookings.booking_status'))
                    ->badge()
                    ->formatStateUsing(fn (JourneyBookingStatus $state): string => $state->label())
                    ->color(fn (JourneyBookingStatus $state): string => $state->color())
                    ->sortable(),
                TextColumn::make('departure.driver.name')
                    ->label(__('admin.journey_bookings.driver'))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('departure.tourGuide.name')
                    ->label(__('admin.journey_bookings.tour_guide'))
                    ->placeholder('-')
                    ->toggleable(),
                // ── The money, for an administrator authorised to read it ──
                //
                // Three questions the audit found unanswerable from this
                // list: what was agreed, what has come in, and what is
                // still owed. All three are DERIVED — the agreed price is
                // the final price or the calculation it was quoted at, and
                // the other two are the collections themselves — so nothing
                // here is a stored payment status or a stored balance that
                // could drift from the records it summarises.
                //
                // No extra query per row: the collections are eager-loaded
                // for the whole page in getEloquentQuery().
                TextColumn::make('final_price_amount')
                    ->label(__('admin.journey_bookings.final_price'))
                    ->state(fn (JourneyBooking $record): ?string => $record->final_price_amount === null
                        && $record->original_price_amount === null
                        // Priced on request. A dash, never a zero.
                        ? null
                        : Money::formatWithCurrency($record->payablePrice()))
                    ->description(fn (JourneyBooking $record): ?string => $record->final_price_amount === null
                        && $record->original_price_amount !== null
                        ? __('admin.journey_bookings.original_price')
                        : null)
                    ->placeholder('-')
                    ->visible(fn (): bool => self::canReadFinancials()),
                TextColumn::make('collected')
                    ->label(__('admin.journey_collections.collected_so_far'))
                    ->state(fn (JourneyBooking $record): string => Money::formatWithCurrency($record->collectedAmount()))
                    ->toggleable()
                    ->visible(fn (): bool => self::canReadFinancials()),
                TextColumn::make('outstanding')
                    ->label(__('admin.journey_collections.outstanding'))
                    ->state(fn (JourneyBooking $record): ?string => $record->final_price_amount === null
                        && $record->original_price_amount === null
                        ? null
                        : Money::formatWithCurrency($record->outstandingCustomerAmount()))
                    ->placeholder('-')
                    ->toggleable()
                    ->visible(fn (): bool => self::canReadFinancials()),
                TextColumn::make('collection_status')
                    ->label(__('admin.journey_bookings.customer_collection'))
                    ->badge()
                    ->state(fn (JourneyBooking $record): string => $record->collectionStatus()->label())
                    ->color(fn (JourneyBooking $record): string => $record->collectionStatus()->color())
                    ->toggleable()
                    ->visible(fn (): bool => self::canReadFinancials()),
            ])
            ->filters([
                Filter::make('outstanding_customers')
                    ->label(__('operations.customer_balances'))
                    ->visible(fn (): bool => self::canReadFinancials())
                    ->query(fn (Builder $query): Builder => self::canReadFinancials()
                        ? $query->whereKey(app(JourneyDashboardFinancials::class)->customers()['ids']) : $query),
                Filter::make('pending_confirmation')
                    ->label(__('operations.pending'))
                    ->query(fn (Builder $query): Builder => JourneyOperationalQueries::pending($query)),
                Filter::make('awaiting_departure')
                    ->label(__('operations.awaiting_departure'))
                    ->query(fn (Builder $query): Builder => JourneyOperationalQueries::awaitingDeparture($query)),
                Filter::make('overdue_unassigned')
                    ->label(__('operations.overdue_unassigned'))
                    ->query(fn (Builder $query): Builder => JourneyOperationalQueries::awaitingDeparture($query)
                        ->whereDate('travel_date', '<', JourneyBusinessDate::today()->toDateString())),
                Filter::make('travel_date')
                    ->label(__('admin.journey_bookings.travel_date'))
                    ->schema([DatePicker::make('date')->label(__('admin.journey_bookings.travel_date'))])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['date'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('travel_date', $date))),
                SelectFilter::make('status')
                    ->label(__('admin.journey_bookings.booking_status'))
                    ->options(JourneyBookingStatus::options()),
                // Filtered through the departure, because that is where the
                // driver and the guide are recorded. The guide-payment filter
                // moved with the obligation to the departures list.
                SelectFilter::make('driver_id')
                    ->label(__('admin.journey_bookings.driver'))
                    ->options(fn (): array => Driver::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('departure', fn (Builder $departures): Builder => $departures->where('driver_id', $data['value'])))
                    ->searchable(),
                SelectFilter::make('tour_guide_id')
                    ->label(__('admin.journey_bookings.tour_guide'))
                    ->options(fn (): array => TourGuide::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->whereHas('departure', fn (Builder $departures): Builder => $departures->where('tour_guide_id', $data['value'])))
                    ->searchable(),
                TrashedFilter::make(),
            ])
            ->recordActions([
                JourneyBookingActions::confirm(),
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
            ->with(['journey', 'departure.driver', 'departure.tourGuide', 'customerCollections'])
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
     * Whether the current administrator may read the company's figures.
     *
     * The same permission the detail page's financial section is behind: an
     * operator who schedules journeys has no business reading what a
     * customer owes.
     */
    private static function canReadFinancials(): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission('journey_bookings.view_financials');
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
     * The chronological story of the money on THIS booking: what this
     * customer paid, and when. Built from the records themselves rather than
     * from any flag, so a line appears only where something actually
     * happened.
     *
     * The guide payment is deliberately absent. It is the departure's
     * obligation, discharged once for every booking on board, and showing it
     * against each of them would read as the company having paid the guide
     * several times.
     *
     * @return array<int, array{at: Carbon|null, label: string, amount: string, who: string|null}>
     */
    private static function cashMovement(JourneyBooking $booking): array
    {
        $entries = [];

        // Every payment, one line each. A booking may have a deposit and a
        // balance, and collapsing them into one figure would hide the
        // history that explains the balance.
        foreach ($booking->customerCollections as $collection) {
            $entries[] = [
                'at' => $collection->collected_at,
                'label' => __('admin.journey_bookings.movement_customer_collection')
                    .' — '.$collection->received_by->label(),
                'amount' => '+'.self::amount($collection->amount, $booking),
                'who' => $collection->driver?->name ?? $collection->recordedBy?->name,
            ];
        }

        usort($entries, fn (array $left, array $right): int => $left['at'] <=> $right['at']);

        return $entries;
    }
}
