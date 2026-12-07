<?php

namespace App\Filament\Resources\JourneyResource\Schemas;

use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyExtras;
use App\Support\Localization\PublicLocales;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

/**
 * Owner-edited costs and per-count markups with a live preview of unsaved
 * state.
 *
 * Three sections, in the order the work is done: what the journey costs to
 * run, what each party size sells for, and what a customer may add to it.
 * Each cost is one row of a table rather than a card, because the screen is
 * read down a column — "is the lunch still 500?" — far more often than any
 * single cost is edited. The stable code each row carries is deliberately
 * absent from it: it is identity, not data, and renaming a cost must never
 * be able to detach it from the history that refers to it.
 */
class JourneyPricingSection
{
    /**
     * The largest party the owner configures a markup for on this form.
     *
     * The fleet's own ceiling is config('journeys.party.group_max'), and it
     * stays there for historical parties. Stored prices above twelve remain
     * intact while this form configures the single-vehicle passenger rows.
     */
    private const OWNER_MAX_PARTY = JourneyCostPricing::AUTO_PRICED_MAX_PARTY;

    /**
     * A. The vehicle every party needs, and the expenses the owner adds to
     * it — one list, each row saying whether it is always charged or only
     * when a customer chooses it.
     */
    public static function operatingCosts(): Section
    {
        $editable = self::canManagePricing();

        return Section::make(__('admin.journey_pricing.section_operating_costs'))
            ->description(__('admin.journey_pricing.section_operating_costs_description'))
            ->schema([
                // The vehicle is costed per category rather than as a row,
                // and it is first because no party size can be sold without
                // the one it travels in: which vehicle a party takes follows
                // from its size, and the departure accounting shares one
                // vehicle between merged Group bookings. A row could express
                // neither, which is why these three cannot be deleted.
                Fieldset::make(__('journey_setup.vehicle_costs'))
                    ->columns(3)
                    ->schema([
                        self::costField('private_vehicle_cost_egp', __('journey_setup.vehicle_private_range'), $editable),
                        self::costField('microbus_cost_egp', __('journey_setup.vehicle_microbus_range'), $editable),
                        // The expected blank on a new journey. A journey
                        // with no minibus priced refuses 9–12 traveller
                        // bookings rather than quoting them from the
                        // microbus's cost.
                        self::costField('minibus_cost_egp', __('journey_setup.vehicle_minibus_range'), $editable),
                    ]),

                Repeater::make('expense_editor')
                    ->label(__('journey_setup.operating_items'))
                    ->table(self::costColumns())
                    ->schema(self::costFields())
                    ->extraItemActions([self::detailsAction()])
                    ->addActionLabel(__('journey_setup.add_cost'))
                    // Six editable controls across a row only fit a normal
                    // desktop without the per-cell input chrome. Below the
                    // repeater's own breakpoint each row stacks into a
                    // labelled list, which is why there is no horizontal
                    // scroller here to get stuck inside.
                    ->compact()
                    ->reorderable()
                    ->maxItems(60)
                    ->defaultItems(0)
                    ->columnSpanFull()
                    ->disabled(! $editable)
                    ->dehydrated($editable)
                    ->live(onBlur: true),

                self::guideServiceField($editable),
            ]);
    }

    /**
     * Which of this journey's own expenses is the tour guide's service — or
     * that it has none.
     *
     * It belongs here, directly under the table it points into. It used to
     * live at the bottom of the collapsed "Availability, weather and
     * cancellation policies" section, two screens from the costs it names
     * and under a heading about weather, where an owner configuring a guide
     * had no reason to look. The guide is an operating expense like the
     * lunch and the permit; the only thing this field adds is which row it
     * is.
     *
     * Blank is a decision, not an omission, so it is an option the owner can
     * actually pick rather than an unlabelled placeholder: a journey that
     * runs with a driver alone creates no guide obligation, and its
     * departures complete without anybody agreeing a fee for somebody who
     * was never there.
     *
     * Mandatory or optional is NOT asked again here. It is the kind on the
     * row itself, shown beside each option, so the decision is made in one
     * place: a mandatory row makes the guide part of every departure, an
     * optional one applies only to the departures a customer chose it on.
     */
    private static function guideServiceField(bool $editable): Select
    {
        return Select::make('guide_service_item_key')
            ->label(__('journey_setup.guide_service_item'))
            ->helperText(__('journey_setup.guide_service_item_help'))
            ->options(fn (Get $get, ?Journey $record): array => [
                '' => __('journey_setup.guide_none'),
                ...self::expenseRowOptions($get, $record),
            ])
            ->selectablePlaceholder(false)
            ->default('')
            ->nullable()
            ->disabled(! $editable)
            ->dehydrated($editable)
            ->columnSpanFull()
            ->live();
    }

    /**
     * D. The one rule that governs the customer's extras rather than any
     * single one of them.
     *
     * It used to sit under the expense table labelled "one of the options is
     * mandatory", where it read as a property of an expense row. It is not:
     * it decides whether a customer may book without adding anything at
     * all. Off — the default, and what every journey that has never been
     * configured has — every extra is genuinely optional.
     *
     * Kept rather than deleted because the booking path, the admin booking
     * form and the catalogue's availability query all read it, and one
     * seeded journey is published on the strength of it.
     */
    public static function customerExtras(): Section
    {
        $editable = self::canManagePricing();

        return Section::make(__('journey_setup.customer_extras'))
            ->description(__('journey_setup.customer_extras_description'))
            ->collapsible()
            ->collapsed()
            ->schema([
                Toggle::make('option_required')
                    ->label(__('journey_setup.option_required'))
                    ->helperText(__('journey_setup.option_required_help'))
                    ->disabled(! $editable)
                    ->dehydrated($editable)
                    ->live(),
            ]);
    }

    /**
     * B. Every party size from one to twelve, priced from the form's current
     * values, with that size's markup editable in its own row.
     *
     * The markup inputs are in the table and nowhere else. They write to the
     * same form state as the registered fields below, so a percentage typed
     * here is saved by the ordinary Save button and recalculates the row it
     * sits in without one.
     */
    public static function preview(): Section
    {
        return Section::make(__('admin.journey_pricing.section_preview'))
            // Keyed so the bulk-markup button on its header is addressable
            // — by Filament internally, and by a test by name.
            ->key('pricing_preview')
            ->description(__('admin.journey_pricing.section_preview_description'))
            ->headerActions([self::applyMarkupToAllAction()])
            ->schema([
                Placeholder::make('pricing_preview')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->content(fn (Get $get): HtmlString => new HtmlString(
                        view('filament.journeys.pricing-preview', self::previewData($get))->render()
                    )),

                // Registered, never rendered: these are what carry the
                // percentages typed in the table into the saved payload.
                // The table's inputs and these fields share one state path,
                // so there is only ever one value per traveller count.
                ...self::markupFields(1, self::OWNER_MAX_PARTY, visible: false),

                // Above twelve there is no input anywhere on this form, and
                // these fields exist only so that saving it does not throw
                // away a larger party size somebody priced before the form
                // stopped offering them. A dehydrated field with no input
                // writes back exactly what it was hydrated with: a journey
                // that never had one still has none after a save, so no
                // party above twelve becomes bookable by passing through
                // this screen.
                ...self::markupFields(self::OWNER_MAX_PARTY + 1, (int) config('journeys.party.group_max'), visible: false),
            ]);
    }

    /**
     * One markup across every party size this form configures — asked for
     * once instead of typed twelve times.
     *
     * The audit counted the twelve. A journey's markup is almost always the
     * same percentage for a party of three as for a party of nine, and an
     * owner was retyping it into every row of the preview, each with its own
     * debounce and its own recalculation.
     *
     * Three things this deliberately is not.
     *
     * It is not a replacement for per-size markups. Every row keeps its own
     * input, and a value typed into a row after this has run overrides it —
     * which is the whole point of offering "fill the blanks only".
     *
     * It is not silent. It is a button, with a modal, that names the figure
     * and says exactly how many rows it is about to change before it changes
     * them; the confirmation is the explicit administrative action, and
     * nothing is written by merely opening it.
     *
     * It is not a change to pricing. It sets the same form state the row
     * inputs set, which the same registered fields dehydrate and the same
     * service prices. No formula and no rounding is touched, and the preview
     * recalculates from the new state the moment the modal closes.
     */
    private static function applyMarkupToAllAction(): Action
    {
        $sizes = range(1, self::OWNER_MAX_PARTY);

        return Action::make('applyMarkupToAll')
            ->label(__('journey_setup.markup_apply_all'))
            ->icon(Heroicon::OutlinedArrowsPointingOut)
            ->link()
            ->visible(fn (): bool => self::canManagePricing())
            ->modalHeading(__('journey_setup.markup_apply_all'))
            ->modalDescription(__('journey_setup.markup_apply_all_description', [
                'from' => 1,
                'to' => self::OWNER_MAX_PARTY,
            ]))
            ->modalSubmitActionLabel(__('journey_setup.markup_apply_all_submit'))
            ->schema([
                TextInput::make('markup')
                    ->label(__('journey_setup.markup_apply_all_value'))
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(9999)
                    ->step('0.01')
                    ->suffix('%')
                    ->required(),

                // Which rows it touches, said as a choice rather than
                // assumed. "Only the empty ones" is first because it is the
                // one that cannot lose a decision somebody already made.
                Select::make('scope')
                    ->label(__('journey_setup.markup_apply_all_scope'))
                    ->options([
                        'blank' => __('journey_setup.markup_apply_all_scope_blank'),
                        'all' => __('journey_setup.markup_apply_all_scope_all'),
                    ])
                    ->default('blank')
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),

                // What is about to happen, counted from the form's current
                // state, before the owner presses the button.
                Placeholder::make('effect')
                    ->hiddenLabel()
                    // Counted from the OUTER form's state, which is what
                    // this writes to. A modal's own $get is scoped to the
                    // modal, so the page's data is read through the
                    // Livewire component itself.
                    ->content(function (Get $get, mixed $livewire) use ($sizes): string {
                        $markups = data_get($livewire->data ?? [], 'passenger_markups');
                        $markups = is_array($markups) ? $markups : [];
                        $all = $get('scope') === 'all';
                        $changing = 0;

                        foreach ($sizes as $size) {
                            $current = $markups[$size] ?? $markups[(string) $size] ?? null;

                            if ($all || blank($current)) {
                                $changing++;
                            }
                        }

                        return __('journey_setup.markup_apply_all_effect', [
                            'changing' => $changing,
                            'total' => count($sizes),
                        ]);
                    }),
            ])
            ->action(function (array $data, Set $set, Get $get) use ($sizes): void {
                $markups = is_array($get('passenger_markups')) ? $get('passenger_markups') : [];
                $all = ($data['scope'] ?? 'blank') === 'all';
                $applied = 0;

                foreach ($sizes as $size) {
                    $current = $markups[$size] ?? $markups[(string) $size] ?? null;

                    if (! $all && filled($current)) {
                        continue;
                    }

                    $set('passenger_markups.'.$size, (string) $data['markup']);
                    $applied++;
                }

                Notification::make()
                    ->title(__('journey_setup.markup_apply_all_done', [
                        'count' => $applied,
                        'markup' => $data['markup'],
                    ]))
                    ->success()
                    ->send();
            });
    }

    /**
     * The operational policies that used to share the pricing section. Not
     * pricing, and moved out of it so the costs and the markup read as one
     * short workflow — but still on this tab, and still the same fields.
     */
    public static function policies(): Section
    {
        $editable = self::canManagePricing();

        return Section::make(__('journey_setup.policies'))
            ->columns(2)
            ->collapsible()
            ->collapsed()
            ->disabled(! $editable)
            ->schema([
                Toggle::make('activity_policy.unavailable')->label(__('journey_setup.activity_unavailable'))->default(false)->dehydrated($editable),
                Toggle::make('activity_policy.required')->label(__('journey_setup.activity_required'))->dehydrated($editable)->live(),
                Select::make('activity_policy.behavior')
                    ->label(__('journey_setup.activity_behavior'))
                    ->options([JourneyExtras::MANDATORY => __('journey_setup.mandatory'), JourneyExtras::OPTIONAL => __('journey_setup.optional')])
                    ->nullable()
                    ->dehydrated($editable)
                    ->live(),

                // Which expense on the table above IS the restricted
                // activity. Chosen by its name; what is stored is the row's
                // stable key, so renaming the expense or translating it
                // never detaches the policy from the thing it restricts.
                //
                // One field on the policy rather than a marker on every
                // expense: a policy restricts one activity, and where that
                // activity is sold is a property of the policy.
                Select::make('activity_policy.item_key')
                    ->label(__('journey_setup.activity_item'))
                    ->helperText(__('journey_setup.activity_item_help'))
                    ->options(fn (Get $get): array => self::activityItemOptions($get))
                    ->nullable()
                    ->required(fn (Get $get): bool => (bool) $get('activity_policy.required'))
                    ->dehydrated($editable)
                    ->columnSpanFull()
                    ->live(),
                TextInput::make('activity_policy.minimum_age')->label(__('journey_setup.minimum_age'))->numeric()->minValue(0)->nullable()->dehydrated($editable),
                Textarea::make('activity_policy.eligibility')->label(__('journey_setup.eligibility'))->dehydrated($editable)->columnSpanFull(),
                Textarea::make('activity_policy.weather')->label(__('journey_setup.weather'))->dehydrated($editable),
                Textarea::make('activity_policy.cancellation')->label(__('journey_setup.cancellation'))->dehydrated($editable),
                Toggle::make('activity_policy.approved')->label(__('journey_setup.policy_approved'))->dehydrated($editable)->columnSpanFull(),

                // The guide-service association used to be the last field of
                // this section. It is an operating expense decision and now
                // sits under the expense table itself — see
                // JourneyPricingSection::guideServiceField().
            ]);
    }

    /**
     * The expense rows that could be the restricted activity, by the name
     * the owner gave them — read from the form's current state, so a row
     * added a moment ago can be chosen without saving first.
     *
     * Only the rows of the kind the policy's `behavior` says the activity is
     * sold as are offered: an activity included in the price is a mandatory
     * expense, and one the customer chooses is an optional extra. Choosing
     * from the wrong list would record a policy that governs nothing.
     *
     * @return array<string, string>
     */
    /**
     * Every expense row on the table above, by the name the owner gave it —
     * read from the form's current state, so a row added a moment ago can be
     * chosen without saving first.
     *
     * Both kinds are offered, because which list a row is in is exactly what
     * decides whether the service it names is included in the price or
     * chosen by the customer.
     *
     * @return array<string, string>
     */
    private static function expenseRowOptions(Get $get, ?Journey $record = null): array
    {
        $options = [];

        // The journey's saved rows as well as the ones on screen. A form
        // that offered only the editor's current state would refuse the
        // journey's own stored configuration whenever the editor had not
        // been hydrated, and saving would then silently clear which expense
        // the guide's service is.
        if ($record !== null) {
            $options = app(JourneyExtras::class)->budgetedItemOptions($record);
        }

        $rows = $get('expense_editor');

        if (! is_array($rows)) {
            return $options;
        }

        foreach ($rows as $row) {
            if (! is_array($row) || ! filled($row['key'] ?? null)) {
                continue;
            }

            $options[$row['key']] = self::rowOptionLabel($row);
        }

        return $options;
    }

    /**
     * An expense row as it reads in a select: its name in the language the
     * panel is in, and whether it is included in the price or chosen by the
     * customer.
     *
     * The kind is part of the label because it is what the choice means. An
     * owner picking the guide's service is deciding whether every departure
     * has a guide or only the ones a customer paid for one on, and that
     * follows from the row — so it is on the row's own line rather than left
     * to be looked up in the table above.
     *
     * @param  array<string, mixed>  $row
     */
    private static function rowOptionLabel(array $row): string
    {
        $labels = is_array($row['label'] ?? null) ? $row['label'] : [];

        $name = $labels[app()->getLocale()]
            ?? $labels[PublicLocales::default()]
            ?? __('journey_setup.unnamed_expense');

        $kind = ($row['kind'] ?? JourneyExtras::MANDATORY) === JourneyExtras::OPTIONAL
            ? __('journey_setup.kind_optional')
            : __('journey_setup.kind_mandatory');

        return filled($name)
            ? "$name — $kind"
            : __('journey_setup.unnamed_expense')." — $kind";
    }

    private static function activityItemOptions(Get $get): array
    {
        $rows = $get('expense_editor');

        if (! is_array($rows)) {
            return [];
        }

        $behavior = $get('activity_policy.behavior');
        $options = [];

        foreach ($rows as $row) {
            if (! is_array($row) || ! filled($row['key'] ?? null)) {
                continue;
            }

            $kind = $row['kind'] ?? JourneyExtras::MANDATORY;

            if ($behavior !== null && $kind !== $behavior) {
                continue;
            }

            $options[$row['key']] = self::rowOptionLabel($row);
        }

        return $options;
    }

    /**
     * The preview's data, calculated through the same service the booking
     * path uses.
     *
     * The Journey instance is unsaved and never saved: it exists only to
     * carry the form's current values into JourneyCostPricing. That is what
     * makes the preview reflect unsaved edits while remaining impossible to
     * disagree with a real quote.
     *
     * @return array{rows: list<array<string, mixed>>, markups: array<int|string, mixed>, editable: bool, anyLoss: bool, exchangeRate: string|null}
     */
    private static function previewData(Get $get): array
    {
        $draft = new Journey;

        foreach (Journey::PRICING_COLUMNS as $column) {
            $value = $get($column);
            $draft->setAttribute($column, $value === '' ? null : $value);
        }

        // The owner's one expense list, as the three the pricing service
        // reads — so an expense added, switched to optional or disabled
        // here changes the table before anything is saved.
        $editorRows = $get('expense_editor');

        if (is_array($editorRows)) {
            foreach (app(JourneyExtras::class)->fromEditorRows(array_values($editorRows)) as $attribute => $value) {
                $draft->setAttribute($attribute, $value);
            }
        }

        // USD on the selling side, as every journey is. Set explicitly
        // because the service checks it, and an unsaved model has no default
        // from the database.
        $draft->setAttribute('currency', Money::CURRENCY);

        $rows = app(JourneyCostPricing::class)->previewTable($draft);
        $anyLoss = false;

        foreach ($rows as $index => $row) {
            // Said in the owner's words, not the engine's: the raw field
            // names are the names of columns and JSON keys, and the person
            // reading this row has never seen either.
            $rows[$index]['missing'] = self::readableMissing($row['missing']);

            if ($row['price'] !== null && Money::isNegative($row['price']->allAdultProfitUsd())) {
                $anyLoss = true;
            }
        }

        return [
            'rows' => $rows,
            // Read from form state rather than from the priced rows: a row
            // that cannot be priced yet still has to show the percentage
            // already typed into it.
            'markups' => is_array($get('passenger_markups')) ? $get('passenger_markups') : [],
            'editable' => self::canManagePricing(),
            // A warning, never an adjustment: no price on this screen is
            // changed by it.
            'anyLoss' => $anyLoss,
            'exchangeRate' => JourneyPricingSetting::egpPerUsd(),
        ];
    }

    /**
     * What is still missing for a party size, as the owner would say it.
     *
     * @param  list<string>  $missing
     * @return list<string>
     */
    private static function readableMissing(array $missing): array
    {
        $readable = [];

        foreach ($missing as $field) {
            if (str_starts_with($field, 'passenger_markups.')) {
                $readable[] = __('journey_setup.missing_markup');

                continue;
            }

            $key = $field === 'egp_per_usd'
                ? 'admin.journey_pricing.field_egp_per_usd'
                : 'admin.journey_pricing.field_'.$field;

            // A cost item's own name arrives here already readable, and has
            // no translation key of its own.
            $readable[] = __($key) === $key ? $field : __($key);
        }

        return array_values(array_unique($readable));
    }

    /**
     * The six columns, in the order costFields() produces them.
     *
     * The widths stop short of 100% on purpose: the repeater adds a drag
     * handle column and an actions column of its own, and percentages that
     * already account for the whole table squeeze the two selects until
     * their options are unreadable. Every header wraps, so a narrowed
     * window costs a line of header rather than a column.
     *
     * @return list<TableColumn>
     */
    private static function costColumns(): array
    {
        return [
            TableColumn::make(__('journey_setup.label'))->markAsRequired()->wrapHeader()->width('24%'),
            TableColumn::make(__('journey_setup.cost'))->wrapHeader()->width('15%'),
            TableColumn::make(__('journey_setup.basis'))->markAsRequired()->wrapHeader()->width('19%'),
            TableColumn::make(__('journey_setup.kind'))->markAsRequired()->wrapHeader()->width('14%'),
            TableColumn::make(__('journey_setup.customer_charge'))->wrapHeader()->width('15%'),
            TableColumn::make(__('journey_setup.enabled'))->wrapHeader()->width('7%'),
        ];
    }

    /**
     * One cost row: a name the owner chose, an amount, how it is counted,
     * who it applies to, and whether it counts at all.
     *
     * ORDER IS THE LAYOUT. A table repeater maps this list onto
     * costColumns() by position, and Filament stops rendering a row once it
     * has filled the last column — so the first six entries here are the six
     * columns, in the header's order, and everything after them is state the
     * row carries without ever being drawn. A field that is merely
     * ->hidden() still takes a column (only Filament\Forms\Components\Hidden
     * is skipped), which is why the invisible fields are last rather than
     * beside the value they belong to. Adding a seventh column means adding
     * a seventh entry here, before this comment's block.
     *
     * No code field. A row's `key` is its identity — booking snapshots,
     * departure costing and the publication checks all name costs by it —
     * so it is assigned once, out of sight, and never rewritten by an edit
     * to the name beside it (see JourneyExtras::assignMissingKeys).
     *
     * @return list<Field>
     */
    private static function costFields(): array
    {
        return [
            // ── Column 1: the name, in the language the form is authored in.
            TextInput::make('label.'.PublicLocales::default())
                ->label(__('journey_setup.label'))
                ->required()
                ->maxLength(255)
                ->live(onBlur: true),

            // ── Column 2: what the supplier is paid, in their currency.
            TextInput::make('cost_egp')
                ->label(__('journey_setup.cost'))
                ->numeric()->minValue(0)->maxValue(9999999)->step('0.01')
                ->nullable()
                ->suffix(Egp::CURRENCY)
                ->live(onBlur: true),

            // ── Column 3: two choices, in the owner's words: charged for
            // each traveller, or charged once. What "once" means differs by
            // kind and is not the owner's problem to express — a mandatory
            // cost is bought once for the journey and shared by merged Group
            // bookings, while a customer's extra belongs to their own
            // booking. A row already stored on a third basis keeps it as a
            // choice so that opening the form cannot silently rewrite it.
            Select::make('basis')
                ->label(__('journey_setup.basis'))
                ->options(fn (Get $get): array => self::basisOptions(
                    is_string($get('kind')) ? $get('kind') : JourneyExtras::MANDATORY,
                    is_string($get('basis')) ? $get('basis') : null,
                ))
                ->selectablePlaceholder(false)
                ->default('per_traveler')
                ->required()
                ->live(),

            // ── Column 4: whether the price includes it, or the customer
            // chooses it. The one field on the row that changes the shape of
            // the rest of it, so it is live.
            Select::make('kind')
                ->label(__('journey_setup.kind'))
                ->options([
                    JourneyExtras::MANDATORY => __('journey_setup.kind_mandatory'),
                    JourneyExtras::OPTIONAL => __('journey_setup.kind_optional'),
                ])
                ->selectablePlaceholder(false)
                ->default(JourneyExtras::MANDATORY)
                ->required()
                ->live(),

            // ── Column 5: only a customer choice has one, and a choice
            // without one cannot be offered: the quote refuses rather than
            // guessing a charge for it. Absent rather than greyed out on a
            // mandatory row — there is no charge to show, and a disabled
            // input invites the owner to wonder what would unlock it. The
            // cell itself stays, so the column below it does not shift.
            TextInput::make('selling_price_usd')
                ->label(__('journey_setup.customer_charge'))
                ->numeric()->minValue(0)->maxValue(9999999)->step('0.01')
                ->nullable()
                ->suffix(Money::CURRENCY)
                ->required(fn (Get $get): bool => $get('kind') === JourneyExtras::OPTIONAL)
                ->visible(fn (Get $get): bool => $get('kind') === JourneyExtras::OPTIONAL)
                ->live(onBlur: true),

            // ── Column 6: whether the row counts at all.
            Toggle::make('enabled')
                ->label(__('journey_setup.enabled'))
                ->inline(false)
                ->default(true)
                ->live(),

            // ── Past the last column: registered, dehydrated, never drawn ──

            // Saving the row carries its identity through, and the owner
            // neither types a code nor sees one.
            //
            // The default is what makes a row ADDED to this table usable at
            // once. Until the key existed, a new row could not be named by
            // the guide-service or activity-policy select — both offer rows
            // by their key — so associating a cost the owner had just typed
            // meant saving, waiting for the reload and starting again.
            // Assigned here, the row is selectable the moment it appears.
            // Rows already stored keep their own key: fill() overwrites a
            // default, and nothing here ever rewrites an existing one.
            TextInput::make('key')
                ->default(fn (): string => JourneyExtras::newItemKey())
                ->hidden()
                ->dehydratedWhenHidden(),

            // Every other language the name is stored in. A repeater row
            // saves what its fields hold, so a language with no field here
            // would be dropped by any save of the form — silently deleting
            // translations nobody touched. They are edited through the
            // details button.
            ...array_map(
                fn (string $locale): TextInput => TextInput::make("label.$locale")->hidden()->dehydratedWhenHidden(),
                array_values(array_diff(PublicLocales::stored(), [PublicLocales::default()])),
            ),

            // Not edited anywhere on this form any more. An expense that
            // applies to one kind of booking only is a rule the owner was
            // being asked to understand before they could enter a lunch,
            // and almost none needs it. Registered and dehydrated all the
            // same, so a journey that was configured with a restricted row
            // keeps charging it exactly as it did.
            TextInput::make('applicability')->default('both')->hidden()->dehydratedWhenHidden(),
        ];
    }

    /**
     * The row's name in the other languages — behind one button instead of
     * a column and six tabs on every row.
     *
     * A mandatory expense is an internal cost and needs no translation at
     * all; a customer's extra is shown to customers in their own language,
     * and the modal says so. Only the languages typed into are written, and
     * they are merged over what is stored: a language left blank here keeps
     * whatever it had, and no blank is ever published as a translation.
     */
    private static function detailsAction(): Action
    {
        $locales = array_values(array_diff([...PublicLocales::content(), 'ar'], [PublicLocales::default()]));

        return Action::make('details')
            ->label(__('journey_setup.row_languages'))
            ->icon(Heroicon::Language)
            // Not ->iconButton(). It was one, and an icon-only control whose
            // only description was an accessible name nobody reads with
            // their eyes is not a discoverable feature: the audit found the
            // translations by reading the source. The button says what it is
            // now, and the tooltip says why a row would want it.
            ->link()
            ->size(Size::Small)
            ->tooltip(__('journey_setup.row_languages_tooltip'))
            ->modalHeading(__('journey_setup.row_details'))
            ->modalDescription(__('journey_setup.translations_help'))
            ->modalWidth(Width::Large)
            ->visible(fn (): bool => self::canManagePricing())
            ->fillForm(fn (array $arguments, Repeater $component): array => [
                'label' => $component->getRawItemState($arguments['item'])['label'] ?? [],
            ])
            ->schema(array_map(
                fn (string $locale): TextInput => TextInput::make("label.$locale")
                    ->label(PublicLocales::nativeName($locale).' ('.strtoupper($locale).')')
                    ->maxLength(255),
                $locales,
            ))
            ->action(function (array $data, array $arguments, Repeater $component): void {
                $state = $component->getState();
                $item = $arguments['item'];

                $state[$item]['label'] = [
                    ...($state[$item]['label'] ?? []),
                    ...array_filter($data['label'] ?? [], fn (mixed $value): bool => filled($value)),
                ];

                $component->state($state);
            });
    }

    /**
     * The bases a row of this kind may be charged on, plus whatever it is
     * already stored on.
     *
     * @return array<string, string>
     */
    private static function basisOptions(string $kind, ?string $current): array
    {
        $offered = $kind === JourneyExtras::OPTIONAL
            ? ['per_traveler', 'per_booking']
            : ['per_traveler', 'per_departure'];

        if ($current !== null && in_array($current, JourneyExtras::BASES, true) && ! in_array($current, $offered, true)) {
            $offered[] = $current;
        }

        return array_combine($offered, array_map(fn (string $basis): string => __("journey_setup.$basis"), $offered));
    }

    /**
     * The markup fields for a range of traveller counts.
     *
     * Invisible ones are still registered and still dehydrated: that is how
     * the percentages edited inside the preview table reach the database,
     * and how they are validated server-side like any other field.
     *
     * @return list<TextInput>
     */
    private static function markupFields(int $from, int $to, bool $visible): array
    {
        $editable = self::canManagePricing();
        $fields = [];

        foreach (range($from, $to) as $count) {
            $field = TextInput::make('passenger_markups.'.$count)
                ->label(__('journey_setup.travelers_count', ['count' => $count]))
                ->numeric()
                ->minValue(0)
                ->maxValue(9999)
                // No upper bound of 100: a markup of 150% is a real
                // commercial choice, unlike a commission percentage. Zero is
                // allowed and means selling at cost, which the preview then
                // shows as zero profit rather than warning about.
                ->step('0.01')
                ->suffix('%')
                ->nullable()
                ->live(onBlur: true)
                ->disabled(! $editable)
                // Undehydrated as well as disabled: a disabled field is a
                // frontend state, and the payload is what actually writes.
                ->dehydrated($editable);

            $fields[] = $visible ? $field : $field->hidden()->dehydratedWhenHidden();
        }

        return $fields;
    }

    private static function costField(string $name, string $helper, bool $editable): TextInput
    {
        return TextInput::make($name)
            ->label(__('admin.journey_pricing.field_'.$name))
            ->helperText($helper)
            ->numeric()
            ->minValue(0)
            ->step('0.01')
            // The currency on the field itself, not only in the label: this
            // is the field somebody types a dollar figure into by mistake.
            ->suffix(Egp::CURRENCY)
            // Blank is "not configured", which refuses to quote. It is never
            // required, because an administrator must be able to return a
            // journey to unbookable.
            ->nullable()
            ->live(onBlur: true)
            ->disabled(! $editable)
            ->dehydrated($editable);
    }

    private static function canManagePricing(): bool
    {
        return (bool) auth('admin')->user()?->can('update', JourneyPricingSetting::class);
    }
}
