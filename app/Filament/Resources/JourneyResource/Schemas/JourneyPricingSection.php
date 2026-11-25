<?php

namespace App\Filament\Resources\JourneyResource\Schemas;

use App\Models\Journey;
use App\Models\JourneyPricingSetting;
use App\Services\Journeys\JourneyCostPricing;
use App\Services\Journeys\JourneyExtras;
use App\Support\Content\Forms\LocaleTabs;
use App\Support\Pricing\Egp;
use App\Support\Transportation\Money;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;

/**
 * The journey form's cost-based pricing controls, and the price table they
 * produce.
 *
 * Why it is its own class: the journey form is already long, and these eight
 * fields are the only ones on it that decide money. Keeping them together
 * makes the permission gate below one decision rather than eight, and makes
 * the pricing section reviewable on its own.
 *
 * Costs are EGP, prices are USD, and every label says which. The section
 * description and each field's suffix repeat it, because the single most
 * expensive mistake available on this form is typing a dollar figure into a
 * pound field — a journey would then be sold at a fiftieth of its cost and
 * nothing would look obviously wrong.
 *
 * The preview is live. The fields are `live(onBlur: true)` and the table is
 * rendered from the FORM's current state, not from the saved row, so an
 * administrator sees what a cost change does before committing to it. It is
 * built by handing the unsaved values to a throwaway Journey instance and
 * asking the same service the booking path uses — no second calculation
 * exists anywhere, so the preview cannot disagree with what a customer is
 * quoted.
 *
 * Permissions are separate from content editing. An editor holding
 * `content.update` may rewrite the itinerary and the photographs; changing
 * what the journey sells for needs `journey_pricing.update`, and without it
 * every field here is disabled AND undehydrated, so a crafted Livewire
 * payload cannot write one either.
 */
class JourneyPricingSection
{
    /**
     * The operating costs, in the currency suppliers are paid in.
     */
    public static function operatingCosts(): Section
    {
        $editable = self::canManagePricing();

        return Section::make(__('admin.journey_pricing.section_operating_costs'))
            ->description(__('admin.journey_pricing.section_operating_costs_description'))
            ->columns(2)
            ->schema([
                self::costField('permit_cost_per_traveler_egp', __('admin.journey_pricing.helper_per_traveller'), $editable),
                self::costField('meal_cost_per_traveler_egp', __('admin.journey_pricing.helper_per_traveller'), $editable),
                self::costField('private_vehicle_cost_egp', __('admin.journey_pricing.helper_per_departure'), $editable),
                self::costField('microbus_cost_egp', __('admin.journey_pricing.helper_per_departure'), $editable),
                // The expected blank. A journey with no minibus priced
                // refuses 9–16 traveller bookings rather than quoting them
                // from the microbus's cost, and the helper says so.
                self::costField('minibus_cost_egp', __('admin.journey_pricing.helper_minibus'), $editable),
                self::costField('guide_cost_egp', __('admin.journey_pricing.helper_per_departure'), $editable),
            ]);
    }

    /**
     * The markup. Its own section because it is a commercial decision rather
     * than a supplier cost, and because the description has to correct the
     * markup/margin confusion before somebody types 26 meaning 35.
     */
    public static function markup(): Section
    {
        $editable = self::canManagePricing();

        return Section::make(__('admin.journey_pricing.section_markup'))
            ->description(__('admin.journey_pricing.section_markup_description'))
            ->columns(2)
            ->schema([
                self::markupField('private_markup_percentage', __('admin.journey_pricing.helper_markup_private'), $editable),
                self::markupField('group_markup_percentage', __('admin.journey_pricing.helper_markup_group'), $editable),
            ]);
    }

    /**
     * Every party size this journey supports, priced from the form's current
     * values. Read-only, and collapsed by default so it does not push the
     * rest of the form off the screen.
     */
    public static function preview(): Section
    {
        return Section::make(__('admin.journey_pricing.section_preview'))
            ->description(__('admin.journey_pricing.section_preview_description'))
            ->collapsible()
            ->collapsed()
            ->schema([
                Placeholder::make('pricing_preview')
                    ->hiddenLabel()
                    ->content(fn (Get $get): HtmlString => new HtmlString(
                        view('filament.journeys.pricing-preview', self::previewData($get))->render()
                    )),
            ]);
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
     * @return array{rows: list<array<string, mixed>>, anyLoss: bool, exchangeRate: string|null}
     */
    private static function previewData(Get $get): array
    {
        $draft = new Journey;

        foreach (Journey::PRICING_COLUMNS as $column) {
            $value = $get($column);
            $draft->setAttribute($column, $value === '' ? null : $value);
        }

        // USD on the selling side, as every journey is. Set explicitly
        // because the service checks it, and an unsaved model has no default
        // from the database.
        $draft->setAttribute('currency', Money::CURRENCY);

        $rows = app(JourneyCostPricing::class)->previewTable($draft);

        $anyLoss = false;

        foreach ($rows as $row) {
            if ($row['price'] !== null && Money::isNegative($row['price']->allAdultProfitUsd())) {
                $anyLoss = true;

                break;
            }
        }

        return [
            'rows' => $rows,
            // A warning, never an adjustment: no price on this screen is
            // changed by it.
            'anyLoss' => $anyLoss,
            'exchangeRate' => JourneyPricingSetting::egpPerUsd(),
        ];
    }

    public static function extras(): Section
    {
        $editable = self::canManagePricing();
        $fields = static fn (): array => [
            TextInput::make('key')->label(__('journey_setup.code'))->required()->alphaDash()->maxLength(64)->distinct(),
            LocaleTabs::make('expense_label', fn (string $locale): array => [
                TextInput::make("label.$locale")->label(__('journey_setup.label'))->required($locale === 'en')->maxLength(255),
            ]),
            Select::make('basis')->label(__('journey_setup.basis'))->options(array_combine(JourneyExtras::BASES, array_map(fn (string $basis): string => __("journey_setup.$basis"), JourneyExtras::BASES)))->required(),
            TextInput::make('cost_egp')->label(__('journey_setup.cost'))->numeric()->minValue(0)->maxValue(9999999)->step('0.01')->nullable()->suffix('EGP'),
            Toggle::make('enabled')->label(__('journey_setup.enabled'))->default(true),
        ];

        return Section::make(__('journey_setup.extras'))
            ->description(__('journey_setup.additive_warning'))
            ->disabled(! $editable)
            ->schema([
                Repeater::make('expense_components')->label(__('journey_setup.expenses'))->schema($fields())->maxItems(30)->defaultItems(0)->dehydrated($editable)->live(onBlur: true),
                Repeater::make('booking_options')->label(__('journey_setup.options'))->schema($fields())->maxItems(30)->defaultItems(0)->dehydrated($editable)->live(onBlur: true),
                Toggle::make('option_required')->label(__('journey_setup.option_required'))->dehydrated($editable)->live(),
                Toggle::make('activity_policy.unavailable')->label(__('journey_setup.activity_unavailable'))->default(false)->dehydrated($editable),
                Toggle::make('activity_policy.required')->label(__('journey_setup.activity_required'))->dehydrated($editable),
                Select::make('activity_policy.behavior')->label(__('journey_setup.activity_behavior'))->options(['mandatory' => __('journey_setup.mandatory'), 'optional' => __('journey_setup.optional')])->nullable()->dehydrated($editable),
                Textarea::make('activity_policy.eligibility')->label(__('journey_setup.eligibility'))->dehydrated($editable),
                TextInput::make('activity_policy.minimum_age')->label(__('journey_setup.minimum_age'))->numeric()->minValue(0)->nullable()->dehydrated($editable),
                Textarea::make('activity_policy.weather')->label(__('journey_setup.weather'))->dehydrated($editable),
                Textarea::make('activity_policy.cancellation')->label(__('journey_setup.cancellation'))->dehydrated($editable),
                Toggle::make('activity_policy.approved')->label(__('journey_setup.policy_approved'))->dehydrated($editable),
            ]);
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
            // Undehydrated as well as disabled: a disabled field is a
            // frontend state, and the payload is what actually writes.
            ->dehydrated($editable);
    }

    private static function markupField(string $name, string $helper, bool $editable): TextInput
    {
        return TextInput::make($name)
            ->label(__('admin.journey_pricing.field_'.$name))
            ->helperText($helper)
            ->numeric()
            ->minValue(0)
            // No upper bound of 100: a markup of 150% is a real commercial
            // choice, unlike a commission percentage. Zero is allowed and
            // means selling at cost, which the preview then shows as zero
            // profit rather than warning about.
            ->step('0.01')
            ->suffix('%')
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
