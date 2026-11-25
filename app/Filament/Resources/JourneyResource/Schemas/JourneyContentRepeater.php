<?php

namespace App\Filament\Resources\JourneyResource\Schemas;

use App\Enums\JourneyContentGroup;
use App\Support\Content\Forms\LocaleTabs;
use App\Support\Filament\Forms\IconUpload;
use App\Support\Journeys\JourneyIcon;
use App\Support\Localization\PublicLocales;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;

/**
 * The inline editor for one of a journey's four ordered card lists —
 * feature cards, itinerary stops, included entries, good-to-know entries.
 *
 * All four are the same shape, so they are the same repeater with a
 * different relationship and a different group stamped on the rows it
 * creates. The admin never sees a "group" field: which list a row belongs
 * to is decided by which repeater it was added in.
 *
 * Each row's text is grouped into one tab per content language (the same
 * LocaleTabs as How Booking Works), so only the selected language's inputs
 * are on screen; the icon, the time label and the position are shared and
 * stored once. Drag-and-drop order is written to `sort_order`, so there is
 * no manual position field to keep in step.
 *
 * An uploaded icon takes precedence over the selected library icon.
 */
class JourneyContentRepeater
{
    public static function make(
        JourneyContentGroup $group,
        string $relationship,
        string $label,
        string $addLabel,
    ): Repeater {
        $repeater = Repeater::make($relationship)
            ->label($label)
            ->relationship($relationship)
            ->orderColumn('sort_order')
            ->reorderable()
            ->collapsible()
            ->collapsed()
            ->defaultItems(0)
            ->addActionLabel($addLabel)
            ->itemLabel(fn (array $state): ?string => self::rowLabel($state))
            // The list a row belongs to is the repeater it was added in.
            // Stamped on create rather than offered as a field, so a row can
            // never end up in a list the admin was not editing.
            ->mutateRelationshipDataBeforeCreateUsing(function (array $data) use ($group): array {
                $data['group'] = $group->value;

                return $data;
            })
            ->schema(self::rowSchema($group))
            ->columnSpanFull();

        return $repeater;
    }

    /** @return list<mixed> */
    private static function rowSchema(JourneyContentGroup $group): array
    {
        $shared = [];

        // "07:00" needs a third of a row, not a whole one, so it keeps a
        // single narrow column of its own above the icon pair.
        if ($group->usesTimeLabel()) {
            $shared[] = Grid::make(['default' => 1, 'md' => 3])->schema([
                TextInput::make('time_label')
                    ->label(__('admin.journeys.field_time_label'))
                    ->helperText(__('admin.journeys.field_time_label_helper'))
                    ->maxLength(32),
            ]);
        }

        $shared[] = Select::make('icon')
            ->label(__('admin.journeys.field_icon'))
            ->options(JourneyIcon::contentOptions())
            ->searchable();
        $shared[] = IconUpload::pair();

        return [
            ...$shared,
            LocaleTabs::make(
                'journey_'.$group->value.'_locales',
                fn (string $locale): array => self::localeFields($locale),
            ),
        ];
    }

    /**
     * One language's inputs for a row. The language is named by the tab and
     * repeated in each field's validation attribute, so an error raised in a
     * tab the admin is not looking at still says which language it came
     * from.
     *
     * @return list<mixed>
     */
    private static function localeFields(string $locale): array
    {
        $language = PublicLocales::nativeName($locale);

        return [
            TextInput::make("title.{$locale}")
                ->label(__('admin.journeys.field_title'))
                ->validationAttribute(__('admin.journeys.field_title')." ({$language})")
                ->maxLength(255),
            Textarea::make("description.{$locale}")
                ->label(__('admin.journeys.field_description'))
                ->validationAttribute(__('admin.journeys.field_description')." ({$language})")
                ->rows(3)
                ->maxLength(2000),
        ];
    }

    /** A collapsed row is identified by its title in the admin's own language, falling back to any written one. */
    public static function rowLabel(array $state): ?string
    {
        $title = $state['title'] ?? null;

        if (! is_array($title)) {
            return null;
        }

        foreach ([app()->getLocale(), ...PublicLocales::stored()] as $locale) {
            if (filled($title[$locale] ?? null)) {
                return $title[$locale];
            }
        }

        return __('admin.journeys.untitled_row');
    }
}
