<?php

namespace App\Filament\Resources\JourneyResource\Schemas;

use App\Support\Localization\PublicLocales;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;

/**
 * Every translatable field a journey owns, built for one content language.
 *
 * Called once per language by LocaleTabs, so an editor working in German
 * sees German fields and nothing else, while the journey's shared settings
 * — price, slug, icons, media, ordering, status, relations — stay outside
 * the tabs and are stored once.
 *
 * The fields are grouped the way the public page is: what the card shows,
 * then the overview, then one group per detail tab, then the search-engine
 * copy, so an editor can find the field that produces a given line on the
 * page.
 */
class JourneyTextFields
{
    /** @return list<mixed> */
    public static function forLocale(string $locale): array
    {
        $language = PublicLocales::nativeName($locale);

        return [
            Fieldset::make(__('admin.journeys.section_basics'))
                ->columns(2)
                ->schema([
                    // The title, in this language — ONE input per language
                    // and no more. The default language's lives in the
                    // identity panel at the top of the form, where a journey
                    // is named before it is given an address, so this slot
                    // says where it is rather than rendering a second field
                    // bound to the same state. Two inputs over one value
                    // disagree the moment somebody types in the one they
                    // found first.
                    $locale === PublicLocales::default()
                        ? Placeholder::make("title_elsewhere_{$locale}")
                            ->label(__('admin.journeys.field_title'))
                            ->content(__('admin.journeys.field_title_moved', ['language' => $language]))
                        : self::text('title', $locale, $language, 'field_title'),
                    self::text('badge', $locale, $language, 'field_badge', 'field_badge_helper'),
                    self::text('location_label', $locale, $language, 'field_location_label', 'field_location_label_helper'),
                    self::text('duration_label', $locale, $language, 'field_duration_label', 'field_duration_label_helper'),
                    self::text('group_label', $locale, $language, 'field_group_label', 'field_group_label_helper'),
                    self::text('image_alt', $locale, $language, 'field_image_alt', 'field_image_alt_helper'),
                    self::textarea('short_description', $locale, $language, 'field_short_description', 'field_short_description_helper')
                        ->columnSpanFull(),
                    self::tags($locale, $language),
                ]),

            Fieldset::make(__('admin.journeys.field_overview'))
                ->schema([
                    self::textarea('overview', $locale, $language, 'field_overview')->rows(6),
                ]),

            Fieldset::make(__('admin.journeys.section_itinerary'))
                ->columns(2)
                ->schema([
                    self::text('itinerary_heading', $locale, $language, 'field_itinerary_heading'),
                    self::text('itinerary_media_title', $locale, $language, 'field_itinerary_media_title'),
                    self::textarea('itinerary_intro', $locale, $language, 'field_itinerary_intro')->columnSpanFull(),
                ]),

            Fieldset::make(__('admin.journeys.section_included'))
                ->schema([
                    self::text('included_heading', $locale, $language, 'field_included_heading'),
                    self::textarea('included_intro', $locale, $language, 'field_included_intro'),
                ]),

            Fieldset::make(__('admin.journeys.section_gallery'))
                ->schema([
                    self::textarea('gallery_intro', $locale, $language, 'field_gallery_intro'),
                ]),

            Fieldset::make(__('admin.journeys.section_good_to_know'))
                ->schema([
                    self::text('good_to_know_heading', $locale, $language, 'field_good_to_know_heading'),
                    self::textarea('good_to_know_intro', $locale, $language, 'field_good_to_know_intro'),
                ]),

            Fieldset::make(__('admin.journeys.section_seo'))
                ->schema([
                    self::text('meta_title', $locale, $language, 'field_meta_title'),
                    self::textarea('meta_description', $locale, $language, 'field_meta_description')
                        ->rows(3)
                        ->maxLength(500),
                ]),
        ];
    }

    /**
     * The chips under the card's description. One shared, ordered list:
     * each tab edits the same rows in its own language, so adding a tag in
     * one language adds it to all of them rather than forking the list per
     * language — the same arrangement the Website Content bullet lists use.
     */
    private static function tags(string $locale, string $language): Repeater
    {
        return Repeater::make('tags')
            ->label(__('admin.journeys.field_tags'))
            ->reorderable()
            ->defaultItems(0)
            ->addActionLabel(__('admin.journeys.field_tags_add'))
            ->itemLabel(fn (array $state): ?string => self::firstFilled($state))
            ->schema([
                TextInput::make($locale)
                    ->label(__('admin.journeys.field_tag'))
                    ->validationAttribute(__('admin.journeys.field_tag')." ({$language})")
                    ->maxLength(100),
            ])
            ->columnSpanFull();
    }

    private static function firstFilled(array $state): ?string
    {
        foreach ([app()->getLocale(), ...PublicLocales::stored()] as $locale) {
            if (filled($state[$locale] ?? null)) {
                return $state[$locale];
            }
        }

        return null;
    }

    private static function text(string $attribute, string $locale, string $language, string $labelKey, ?string $helperKey = null): TextInput
    {
        $field = TextInput::make("{$attribute}.{$locale}")
            ->label(__("admin.journeys.{$labelKey}"))
            ->validationAttribute(__("admin.journeys.{$labelKey}")." ({$language})")
            ->maxLength(255);

        return $helperKey === null ? $field : $field->helperText(__("admin.journeys.{$helperKey}"));
    }

    private static function textarea(string $attribute, string $locale, string $language, string $labelKey, ?string $helperKey = null): Textarea
    {
        $field = Textarea::make("{$attribute}.{$locale}")
            ->label(__("admin.journeys.{$labelKey}"))
            ->validationAttribute(__("admin.journeys.{$labelKey}")." ({$language})")
            ->rows(4)
            ->maxLength(5000);

        return $helperKey === null ? $field : $field->helperText(__("admin.journeys.{$helperKey}"));
    }
}
