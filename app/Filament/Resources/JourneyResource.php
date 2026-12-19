<?php

namespace App\Filament\Resources;

use App\Enums\ContentStatus;
use App\Enums\JourneyContentGroup;
use App\Filament\Resources\JourneyResource\Pages\CreateJourney;
use App\Filament\Resources\JourneyResource\Pages\EditJourney;
use App\Filament\Resources\JourneyResource\Pages\ListJourneys;
use App\Filament\Resources\JourneyResource\Schemas\JourneyContentRepeater;
use App\Filament\Resources\JourneyResource\Schemas\JourneyPricingSection;
use App\Filament\Resources\JourneyResource\Schemas\JourneyTextFields;
use App\Models\Journey;
use App\Rules\SupportedJourneyVideoUrl;
use App\Services\Journeys\JourneyCatalogue;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyExtras;
use App\Services\Journeys\JourneyPublication;
use App\Support\Content\Forms\LocaleTabs;
use App\Support\Filament\Forms\ImageUpload;
use App\Support\Filament\Tables\Thumbnail;
use App\Support\Journeys\GuideLanguages;
use App\Support\Localization\PublicLocales;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Journeys — the catalogue behind /journeys, /journeys/{slug} and the home
 * page's featured cards.
 *
 * The form is split the way the data is: everything shared across languages
 * (slug, destination, interest, price, guide languages, media, ordering,
 * status, SEO switches, related journeys) sits in the body and is stored
 * once, and everything written per language is gathered into one tab per
 * content language — the same LocaleTabs the How Booking Works editor uses,
 * so switching tabs keeps unsaved text and a validation error in an
 * inactive tab is still reachable.
 *
 * Publication state is gated on content.publish exactly as blog posts are:
 * an editor may rewrite a journey without being able to put it live.
 */
class JourneyResource extends Resource
{
    protected static ?string $model = Journey::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?int $navigationSort = 1;

    public static function getNavigationLabel(): string
    {
        return __('operations.journey_catalogue');
    }

    public static function getModelLabel(): string
    {
        return __('admin.journeys.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.journeys.plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('operations.navigation_journeys');
    }

    /**
     * Turn the pricing form's single expense list back into the three the
     * journey stores, and drop the list itself: it is a way of editing,
     * not a column.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyExpenseEditor(array $data): array
    {
        if (! array_key_exists('expense_editor', $data)) {
            return $data;
        }

        $rows = is_array($data['expense_editor']) ? array_values($data['expense_editor']) : [];
        unset($data['expense_editor']);

        return [...$data, ...app(JourneyExtras::class)->fromEditorRows($rows)];
    }

    /**
     * Whether the current admin may change a journey's publication state.
     * Held apart from content.update, which only covers editing content.
     */
    public static function canManagePublicationState(): bool
    {
        return (bool) auth('admin')->user()?->holdsPermission('content.publish');
    }

    /** @return array<int, string> */
    public static function publicationStateAttributes(): array
    {
        return ['status', 'published_at'];
    }

    /**
     * Eleven sections stacked one above the other made this the longest form
     * in the panel: an editor fixing a price scrolled past four card lists, a
     * gallery and one set of copy per content language to reach it. The same sections are
     * now grouped into five tabs along the way a journey is actually worked
     * on — what it is, what it says, its cards, its pictures, where it points
     * — so each screen holds one job's worth of fields.
     *
     * Nothing is hidden by this. Every tab's panel is rendered up front, so
     * an unsaved edit survives switching tabs and a validation error raised
     * in a tab the editor is not looking at is already in the DOM for
     * Filament to reveal — the same property LocaleTabs relies on. The tab
     * is kept in the query string so a reload, or a link to this form, comes
     * back to the one that was open.
     */
    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            self::identitySection(),
            self::readinessSection(),
            Tabs::make('journey')
                ->persistTabInQueryString()
                ->columnSpanFull()
                ->tabs([
                    Tab::make(__('admin.journeys.tab_journey'))
                        ->icon(Heroicon::OutlinedMapPin)
                        ->schema([
                            self::basicsSection(),
                            self::pricingSection(),
                            self::publishSection(),
                        ]),

                    // Pricing is its own tab, not a panel on the journey
                    // tab. It is the only part of this form that decides
                    // money, it is behind its own permission, and an editor
                    // rewriting an itinerary has no reason to scroll past
                    // eight cost fields to reach the photographs.
                    Tab::make(__('admin.journey_pricing.section_operating_costs'))
                        ->icon(Heroicon::OutlinedCurrencyDollar)
                        ->schema([
                            JourneyPricingSection::operatingCosts(),
                            JourneyPricingSection::preview(),
                            JourneyPricingSection::customerExtras(),
                            JourneyPricingSection::policies(),
                        ]),

                    Tab::make(__('admin.journeys.tab_content'))
                        ->icon(Heroicon::OutlinedLanguage)
                        ->schema([
                            self::contentSection(),
                        ]),

                    Tab::make(__('admin.journeys.tab_cards'))
                        ->icon(Heroicon::OutlinedSquares2x2)
                        ->schema([
                            JourneyContentRepeater::make(
                                JourneyContentGroup::Feature,
                                'features',
                                __('admin.journeys.section_features'),
                                __('admin.journeys.features_add'),
                            ),
                            JourneyContentRepeater::make(
                                JourneyContentGroup::ItineraryStop,
                                'itineraryStops',
                                __('admin.journeys.section_itinerary'),
                                __('admin.journeys.itinerary_add'),
                            ),
                            JourneyContentRepeater::make(
                                JourneyContentGroup::Included,
                                'includedItems',
                                __('admin.journeys.section_included'),
                                __('admin.journeys.included_add'),
                            ),
                            JourneyContentRepeater::make(JourneyContentGroup::Excluded, 'excludedItems', __('journey_setup.exclusions'), __('journey_setup.add_exclusion')),
                            JourneyContentRepeater::make(
                                JourneyContentGroup::GoodToKnow,
                                'goodToKnowItems',
                                __('admin.journeys.section_good_to_know'),
                                __('admin.journeys.good_to_know_add'),
                            ),
                        ]),

                    Tab::make(__('admin.journeys.tab_media'))
                        ->icon(Heroicon::OutlinedPhoto)
                        ->schema([
                            self::mediaSection(),
                            self::gallerySection(),
                        ]),

                    Tab::make(__('admin.journeys.tab_related'))
                        ->icon(Heroicon::OutlinedLink)
                        ->schema([
                            self::relatedSection(),
                            self::seoSection(),
                        ]),
                ]),
        ]);
    }

    /**
     * What the journey is called, and the address that follows from it.
     *
     * The first thing on the form, because it is the first thing an owner
     * knows. It used to be the last: the form opened on a required field
     * called "Slug" that wanted `luxor-day-trip-from-hurghada` typed by
     * hand, while the journey's actual name lived in the Content tab, inside
     * a language tab, four fieldsets down. Somebody creating a journey was
     * being asked for its URL before its name.
     *
     * There is exactly ONE input per language for the title. The default
     * language's is here; every other language's is in the Content tab where
     * it always was, and the Content tab's default-language slot now says
     * where this one is rather than rendering a second field bound to the
     * same state.
     *
     * The slug is generated from the title WHILE THE JOURNEY IS BEING
     * CREATED and never afterwards. An existing journey's address is a
     * promise to every link, index and bookmark that already points at it,
     * so renaming a published journey leaves its slug alone — the field is
     * editable for the rare case that genuinely needs it, and says plainly
     * what editing it costs. There is no redirect policy here and this
     * introduces no need for one.
     */
    private static function identitySection(): Section
    {
        $language = PublicLocales::nativeName(PublicLocales::default());

        return Section::make(__('admin.journeys.section_identity'))
            ->description(__('admin.journeys.section_identity_description'))
            ->icon(Heroicon::OutlinedIdentification)
            ->columns(2)
            ->columnSpanFull()
            ->schema([
                TextInput::make('title.'.PublicLocales::default())
                    ->label(__('admin.journeys.field_title_default', ['language' => $language]))
                    ->helperText(__('admin.journeys.field_title_default_helper', ['language' => $language]))
                    ->validationAttribute(__('admin.journeys.field_title')." ({$language})")
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull()
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (?string $state, Get $get, Set $set, ?Journey $record): void {
                        // Nothing is rewritten on an existing journey, and
                        // nothing is rewritten once the administrator has
                        // typed an address of their own.
                        if ($record !== null || $get('slug_touched')) {
                            return;
                        }

                        $slug = self::availableSlug((string) $state);

                        if ($slug !== null) {
                            $set('slug', $slug);
                        }
                    }),

                TextInput::make('slug')
                    ->label(__('admin.journeys.field_slug'))
                    ->helperText(fn (?Journey $record): string => $record === null
                        ? __('admin.journeys.field_slug_generated_helper')
                        : __('admin.journeys.field_slug_helper'))
                    ->required()
                    ->maxLength(255)
                    ->alphaDash()
                    ->unique(Journey::class, 'slug', ignoreRecord: true)
                    ->columnSpanFull()
                    ->live(onBlur: true)
                    // Typing in this field is the administrator taking the
                    // address over. From then on the title no longer drives
                    // it, even on a journey that has not been saved yet.
                    ->afterStateUpdated(fn (Set $set): mixed => $set('slug_touched', true)),

                // Form state only, never a column: which of the two fields
                // above is in charge.
                Hidden::make('slug_touched')->dehydrated(false),
            ]);
    }

    /**
     * A slug for this title that no other journey already holds.
     *
     * Suffixed rather than left to fail validation: the administrator did
     * not type this field, so refusing their title because an unrelated
     * journey already answers to its address would be a dead end. The value
     * is visible in the field and editable, so nothing is decided behind
     * their back.
     */
    private static function availableSlug(string $title): ?string
    {
        $base = Str::slug($title);

        if ($base === '') {
            return null;
        }

        $slug = $base;

        for ($suffix = 2; $suffix < 100; $suffix++) {
            if (! Journey::withTrashed()->where('slug', $slug)->exists()) {
                return $slug;
            }

            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }

    private static function basicsSection(): Section
    {
        return Section::make(__('admin.journeys.section_basics'))
            ->columns(2)
            ->schema([
                // The slug is no longer entered here: it is derived from the
                // title in the identity panel at the top of the form. See
                // JourneyResource::identitySection().
                Select::make('destination_id')
                    ->label(__('admin.journeys.field_destination'))
                    ->helperText(__('admin.journeys.field_destination_helper'))
                    ->relationship('destination', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => self::translatedName($record))
                    ->searchable()
                    ->preload()
                    ->native(false),
                Select::make('interest_id')
                    ->label(__('admin.journeys.field_interest'))
                    ->helperText(__('admin.journeys.field_interest_helper'))
                    ->relationship('interest', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => self::translatedName($record))
                    ->searchable()
                    ->preload()
                    ->native(false),
                TextInput::make('country_code')
                    ->label(__('admin.journeys.field_country_code'))
                    ->helperText(__('admin.journeys.field_country_code_helper'))
                    ->length(2)
                    ->alpha()
                    ->extraInputAttributes(['style' => 'text-transform: uppercase'])
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? strtoupper($state) : null),
                Select::make('guide_languages')
                    ->label(__('admin.journeys.field_guide_languages'))
                    ->helperText(__('admin.journeys.field_guide_languages_helper'))
                    ->multiple()
                    ->options(fn (): array => GuideLanguages::options())
                    ->native(false),
                TextInput::make('sort_order')
                    ->label(__('admin.journeys.field_sort_order'))
                    ->helperText(__('admin.journeys.field_sort_order_helper'))
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(0),
            ]);
    }

    /**
     * The selling currency.
     *
     * There is no catalogue price field any more. `base_adult_price` was one
     * and set nothing — every price is derived from the operating costs on
     * the Pricing tab — so the column has been removed rather than left on
     * the screen as a number somebody would eventually edit and believe
     * they had changed something. What an old booking was sold at is
     * recorded on that booking, where it cannot be rewritten.
     */
    private static function pricingSection(): Section
    {
        return Section::make(__('admin.journeys.section_pricing'))
            ->description(__('admin.journeys.age_bands_body'))
            ->columns(2)
            ->schema([
                TextInput::make('base_adult_price')
                    ->label(__('admin.journeys.field_base_adult_price'))
                    ->helperText(__('admin.journeys.field_base_adult_price_legacy_helper'))
                    ->numeric()
                    ->minValue(0)
                    ->step('0.01')
                    // Read-only and never written back: the cost model is
                    // the only thing that sets a price now.
                    ->disabled()
                    ->dehydrated(false)
                    ->prefix(fn (Get $get): string => (string) ($get('currency') ?: 'USD')),
                Select::make('currency')
                    ->label(__('admin.journeys.field_currency'))
                    ->helperText(__('admin.journeys.field_currency_helper'))
                    // One option on purpose: the public site formats prices in
                    // US dollars and converts nothing, so offering a second
                    // currency here would display an amount in the wrong one.
                    ->options(['USD' => 'USD'])
                    ->default('USD')
                    ->required()
                    // The single option is what an administrator sees; this
                    // rule is what the request has to satisfy. A select is
                    // a frontend default, and the currency is not one.
                    ->in(['USD'])
                    ->native(false)
                    ->selectablePlaceholder(false),
            ]);
    }

    /**
     * The two pictures a journey owns, side by side rather than one
     * full-width panel above the other: the cover and the itinerary video's
     * poster are a pair, and seeing them together is how an editor notices
     * they do not match. Each one's setting — the cover's focal point, the
     * video's address — sits directly under it.
     */
    private static function mediaSection(): Section
    {
        return Section::make(__('admin.journeys.section_media'))
            ->columns(['default' => 1, 'lg' => 2])
            ->schema([
                ImageUpload::make('cover')
                    ->label(__('admin.journeys.field_cover'))
                    ->helperText(__('admin.journeys.field_cover_helper')),
                ImageUpload::make('itinerary_poster')
                    ->label(__('admin.journeys.field_itinerary_poster'))
                    ->helperText(__('admin.journeys.field_itinerary_poster_helper')),
                TextInput::make('image_position')
                    ->label(__('admin.journeys.field_image_position'))
                    ->helperText(__('admin.journeys.field_image_position_helper'))
                    ->maxLength(50),
                TextInput::make('itinerary_video_url')
                    ->label(__('admin.journeys.field_itinerary_video_url'))
                    ->helperText(__('admin.journeys.field_itinerary_video_url_helper'))
                    ->placeholder('https://www.youtube.com/watch?v=...')
                    // Trimmed before validation, so a pasted address with a
                    // stray space is accepted rather than reported as broken.
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? trim($state) : null)
                    // The address becomes the `src` of an iframe on the public
                    // site, so the field accepts YouTube and Vimeo links only
                    // and nothing else — see SupportedJourneyVideoUrl. The
                    // field stays optional: the rules fire only on a value.
                    ->rules([new SupportedJourneyVideoUrl], fn (?string $state): bool => filled($state))
                    ->maxLength(2048),
            ]);
    }

    private static function contentSection(): Section
    {
        return Section::make(__('admin.journeys.section_content'))
            ->schema([
                LocaleTabs::make(
                    'journey_locales',
                    fn (string $locale): array => JourneyTextFields::forLocale($locale),
                ),
            ]);
    }

    private static function gallerySection(): Repeater
    {
        return Repeater::make('galleryImages')
            ->label(__('admin.journeys.section_gallery'))
            ->relationship('galleryImages')
            ->orderColumn('sort_order')
            ->reorderable()
            ->collapsible()
            ->collapsed()
            ->defaultItems(0)
            ->addActionLabel(__('admin.journeys.gallery_add'))
            ->itemLabel(fn (array $state): ?string => self::galleryRowLabel($state))
            // Two rows abreast once there is room for them: a gallery of a
            // dozen photos was a dozen full-width panels to scroll past.
            ->grid(['default' => 1, 'xl' => 2])
            ->schema([
                ImageUpload::make('image')
                    ->label(__('admin.journeys.field_image'))
                    ->columnSpanFull(),
                LocaleTabs::make(
                    'journey_gallery_locales',
                    fn (string $locale): array => [
                        TextInput::make("alt.{$locale}")
                            ->label(__('admin.journeys.field_photo_alt'))
                            ->validationAttribute(__('admin.journeys.field_photo_alt').' ('.PublicLocales::nativeName($locale).')')
                            ->maxLength(255),
                    ],
                ),
            ])
            ->columnSpanFull();
    }

    private static function relatedSection(): Repeater
    {
        return Repeater::make('relatedLinks')
            ->label(__('admin.journeys.section_related'))
            ->relationship('relatedLinks')
            ->orderColumn('sort_order')
            ->reorderable()
            ->defaultItems(0)
            ->addActionLabel(__('admin.journeys.related_add'))
            // One select per row, so rows sit beside each other rather than
            // each taking a line of its own.
            ->grid(['default' => 1, 'md' => 2])
            ->schema([
                Select::make('related_journey_id')
                    ->label(__('admin.journeys.field_related_journey'))
                    ->required()
                    // A journey never recommends itself: the journey being
                    // edited is left out of the options altogether. The same
                    // journey is never listed twice either — `distinct()`
                    // rejects a duplicate before the unique index would.
                    // `$record` inside a repeater row is that ROW, so the
                    // journey being edited is read from the page instead.
                    ->options(fn ($livewire): array => self::journeyOptions(self::editedJourney($livewire)))
                    ->searchable()
                    ->distinct()
                    ->disableOptionsWhenSelectedInSiblingRepeaterItems()
                    ->native(false),
            ])
            ->columnSpanFull();
    }

    /**
     * What this journey still needs before it can be published — above the
     * tabs, so it is on the screen whichever tab is open.
     *
     * Publication used to be refused in silence: the Publish action threw a
     * validation exception keyed to a field buried in the Publication panel,
     * the confirmation modal stayed open over it, and no notification was
     * raised. An owner pressed Publish, nothing happened, and nothing said
     * why. This panel is the standing answer to "why not?", and EditJourney
     * also names the reason when the button is pressed.
     *
     * Read from the saved record, which is what publication is decided on. A
     * blocker an owner has just typed away therefore clears when they save,
     * and the panel never promises readiness the server would refuse.
     */
    private static function readinessSection(): Section
    {
        return Section::make(__('journey_setup.readiness'))
            ->description(__('journey_setup.readiness_description'))
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->visible(fn (?Journey $record): bool => $record !== null)
            ->columnSpanFull()
            ->schema([
                Placeholder::make('publication_readiness')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->content(function (?Journey $record): HtmlString {
                        $groups = $record === null ? [] : app(JourneyPublication::class)->readiness($record);

                        return new HtmlString(view('filament.journeys.publication-readiness', [
                            'groups' => $groups,
                            'total' => array_sum(array_map(fn (array $group): int => count($group['items']), $groups)),
                        ])->render());
                    }),
            ]);
    }

    private static function publishSection(): Section
    {
        return Section::make(__('admin.journeys.section_publish'))
            ->columns(2)
            ->schema([
                // Disabled rather than hidden so the current state stays
                // visible; CreateJourney and EditJourney re-assert it
                // server-side, since a crafted Livewire payload could set it.
                Select::make('status')
                    ->label(__('admin.journeys.field_status'))
                    ->options([
                        ContentStatus::Draft->value => __('admin.journeys.status_draft'),
                        ContentStatus::Published->value => __('admin.journeys.status_published'),
                        ContentStatus::Archived->value => __('admin.journeys.status_archived'),
                    ])
                    ->required()
                    ->default(ContentStatus::Draft->value)
                    ->native(false)
                    ->disabled(fn (): bool => ! static::canManagePublicationState()),
                DateTimePicker::make('published_at')
                    ->label(__('admin.journeys.field_published_at'))
                    ->nullable()
                    ->disabled(fn (): bool => ! static::canManagePublicationState()),
                Toggle::make('is_featured')
                    ->label(__('admin.journeys.field_is_featured')),
                TextInput::make('featured_sort_order')
                    ->label(__('admin.journeys.field_featured_sort_order'))
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(0),
            ]);
    }

    private static function seoSection(): Section
    {
        return Section::make(__('admin.journeys.section_seo'))
            ->description(__('admin.journeys.field_canonical_url_helper'))
            ->columns(2)
            ->collapsed()
            ->schema([
                TextInput::make('canonical_url')
                    ->label(__('admin.journeys.field_canonical_url'))
                    ->url()
                    ->maxLength(2048)
                    ->columnSpanFull(),
                Toggle::make('is_indexable')
                    ->label(__('admin.journeys.field_is_indexable'))
                    ->default(true),
                Toggle::make('include_in_sitemap')
                    ->label(__('admin.journeys.field_include_in_sitemap'))
                    ->default(true),
            ]);
    }

    /** The journey the form is editing, or null on the create screen. */
    private static function editedJourney(mixed $livewire): ?Journey
    {
        $record = method_exists($livewire, 'getRecord') ? $livewire->getRecord() : null;

        return $record instanceof Journey ? $record : null;
    }

    /**
     * Every other journey, as id => title in the admin's own language.
     *
     * @return array<int, string>
     */
    private static function journeyOptions(?Journey $record): array
    {
        return Journey::query()
            ->when($record?->exists, fn (Builder $query): Builder => $query->whereKeyNot($record->getKey()))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (Journey $journey): array => [$journey->getKey() => self::translatedTitle($journey)])
            ->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // The journey's `cover`, never its `itinerary_poster`: a
                // record with more than one collection must show the one this
                // column is named for.
                Thumbnail::square('cover', 'cover')
                    ->label(__('admin.journeys.column_cover')),
                TextColumn::make('title')
                    ->label(__('admin.journeys.column_title'))
                    ->getStateUsing(fn (Journey $record): string => self::translatedTitle($record))
                    ->description(fn (Journey $record): string => $record->slug)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->where(function (Builder $query) use ($search): void {
                            $query->where('slug', 'like', "%{$search}%");

                            foreach (PublicLocales::content() as $locale) {
                                $query->orWhere("title->{$locale}", 'like', "%{$search}%");
                            }
                        }))
                    ->limit(60),
                TextColumn::make('destination')
                    ->label(__('admin.journeys.column_destination'))
                    ->getStateUsing(fn (Journey $record): ?string => $record->destination ? self::translatedName($record->destination) : null)
                    ->badge(),
                TextColumn::make('interest')
                    ->label(__('admin.journeys.column_interest'))
                    ->getStateUsing(fn (Journey $record): ?string => $record->interest ? self::translatedName($record->interest) : null)
                    ->badge()
                    ->color('gray'),
                // Derived, and named for what it is: there is no stored
                // price column behind this.
                TextColumn::make('lowest_adult_price')
                    ->label(__('admin.journeys.column_price'))
                    ->getStateUsing(function (Journey $record): ?string {
                        $price = app(JourneyCostPricing::class)->lowestAdultPrice($record);

                        return $price === null ? null : 'USD '.$price;
                    })
                    ->sortable(query: fn (Builder $query, string $direction): Builder => app(JourneyCatalogue::class)->applySort($query, $direction === 'asc' ? 'price-asc' : 'price-desc')),
                IconColumn::make('is_featured')
                    ->label(__('admin.journeys.column_featured'))
                    ->boolean()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('admin.journeys.column_status'))
                    ->badge()
                    ->color(fn (ContentStatus $state): string => match ($state) {
                        ContentStatus::Published => 'success',
                        ContentStatus::Draft => 'warning',
                        ContentStatus::Archived => 'gray',
                    })
                    ->formatStateUsing(fn (ContentStatus $state): string => __('admin.journeys.status_'.$state->value)),
                TextColumn::make('sort_order')
                    ->label(__('admin.journeys.column_sort_order'))
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('updated_at')
                    ->label(__('admin.journeys.column_updated_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('destination_id')
                    ->label(__('admin.journeys.column_destination'))
                    ->relationship('destination', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => self::translatedName($record))
                    ->searchable()
                    ->preload(),
                SelectFilter::make('interest_id')
                    ->label(__('admin.journeys.column_interest'))
                    ->relationship('interest', 'slug')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => self::translatedName($record))
                    ->searchable()
                    ->preload(),
                SelectFilter::make('status')
                    ->label(__('admin.journeys.column_status'))
                    ->options([
                        ContentStatus::Draft->value => __('admin.journeys.status_draft'),
                        ContentStatus::Published->value => __('admin.journeys.status_published'),
                        ContentStatus::Archived->value => __('admin.journeys.status_archived'),
                    ]),
                TernaryFilter::make('is_featured')
                    ->label(__('admin.journeys.filter_featured')),
                // "Has the detail page been written yet?" — the catalogue-only
                // records the frontend's fixtures flagged are simply journeys
                // with none of these rows. It is a content-completeness
                // filter, not a publication state.
                Filter::make('has_details')
                    ->label(__('admin.journeys.filter_has_details'))
                    ->query(fn (Builder $query): Builder => $query->whereHas('contentItems')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->defaultSort('sort_order')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['destination', 'interest', 'media']));
    }

    /** A record's name in the admin's own language, falling back to any written one. */
    private static function translatedName(object $record): string
    {
        return self::firstFilledTranslation($record, 'name');
    }

    private static function translatedTitle(Journey $journey): string
    {
        return self::firstFilledTranslation($journey, 'title');
    }

    private static function firstFilledTranslation(object $record, string $attribute): string
    {
        foreach ([app()->getLocale(), ...PublicLocales::stored()] as $locale) {
            $value = $record->getTranslation($attribute, $locale, false);

            if (filled($value)) {
                return $value;
            }
        }

        return (string) ($record->slug ?? '');
    }

    private static function galleryRowLabel(array $state): ?string
    {
        $alt = $state['alt'] ?? null;

        if (! is_array($alt)) {
            return null;
        }

        foreach ([app()->getLocale(), ...PublicLocales::stored()] as $locale) {
            if (filled($alt[$locale] ?? null)) {
                return $alt[$locale];
            }
        }

        return null;
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJourneys::route('/'),
            'create' => CreateJourney::route('/create'),
            'edit' => EditJourney::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([SoftDeletingScope::class]);
    }
}
