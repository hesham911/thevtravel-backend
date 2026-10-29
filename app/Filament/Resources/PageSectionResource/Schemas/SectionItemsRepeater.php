<?php

namespace App\Filament\Resources\PageSectionResource\Schemas;

use App\Enums\ContentStatus;
use App\Support\Content\Definitions\ContentItemFields;
use App\Support\Content\Definitions\ContentSectionDefinition;
use App\Support\Content\Forms\LocaleTabs;
use App\Support\Localization\PublicLocales;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\Builder;

/**
 * The inline editor for a section's `page_section_items` rows, rendered on
 * the section's own edit form (Website Content → page → section → Edit)
 * for every ContentSectionDefinition flagged `section_items`.
 *
 * It is a relationship Repeater over PageSection::items(), so the rows stay
 * ordinary PageSectionItem records — nothing is copied into
 * page_sections.data. Filament reconciles the list on save: rows still
 * present are updated in place (same id, same media), new rows are
 * created, and rows the admin removed are deleted through the model
 * (soft-deleted, since PageSectionItem uses SoftDeletes). Drag-and-drop
 * order is written to `sort_order` (1-based) on every save, so there is no
 * manual sort field to keep in step.
 *
 * Each row's logo/image binds to the item's own `image` media collection
 * (the same one the public PageSectionItemResource exposes as image_url),
 * so an existing upload is only touched when the admin replaces or removes
 * it.
 *
 * Sections whose rows need more than the generic columns (the Home working-
 * process steps: a subtitle, a bullet-list label and the bullet points
 * themselves, plus an uploaded tab icon; the About Us stat cards: a figure
 * plus an uploaded icon) declare those extras through
 * `item_fields` on their ContentSectionDefinition; the text ones are
 * rendered here into the row's `data` JSON (see PageSectionItem::$data /
 * ContentItemFields), the icon into the row's own `icon_image` media
 * collection — paired with an `icon_image_active` upload for its
 * active/selected state where the section declares one — and all stay
 * invisible for every other section. Slider sections (the Home technology
 * banner) instead pair the row's `image` — there the small foreground
 * visual — with a second `background_image` upload side by side, and drop
 * the `icon` slug their slides never used.
 */
class SectionItemsRepeater
{
    /**
     * @param  bool  $localeTabs  Whether each row's translatable text is grouped
     *                            into one tab per public locale (pages that opted
     *                            into LocaleTabs) instead of a field per language
     *                            shown side by side. The row's shared settings —
     *                            icon, link, status, images — stay outside the tabs
     *                            either way, and are stored once.
     */
    public static function make(ContentSectionDefinition $definition, bool $localeTabs = false): Repeater
    {
        $locale = app()->getLocale();

        return Repeater::make('items')
            ->label(__('admin.cms.section_items_label', [
                'section' => $locale === 'ar' ? $definition->labelAr : $definition->labelEn,
            ]))
            ->relationship('items', modifyQueryUsing: fn (Builder $query): Builder => $query->ordered())
            ->orderColumn('sort_order')
            ->reorderable()
            ->collapsible()
            ->defaultItems(0)
            ->addActionLabel(__('admin.cms.section_items_add'))
            ->itemLabel(fn (array $state): ?string => self::itemLabel($state, $locale))
            ->mutateRelationshipDataBeforeCreateUsing(function (array $data): array {
                $data['created_by_admin_id'] = auth('admin')->id();
                $data['updated_by_admin_id'] = auth('admin')->id();

                return $data;
            })
            ->mutateRelationshipDataBeforeSaveUsing(function (array $data): array {
                $data['updated_by_admin_id'] = auth('admin')->id();

                return $data;
            })
            ->schema([
                ...self::translatableFields($definition, $localeTabs),
                ...self::iconImageField($definition),
                ...self::iconUploadFields($definition),
                ...self::imageFields($definition),
                Grid::make(3)->schema([
                    // A navigation target, not necessarily an absolute URL:
                    // relative routes ("/services/x"), anchors, mailto:/tel:
                    // are all valid, so no `url` rule. A list that is pure copy
                    // declares no link, and then nothing is rendered or saved
                    // for it.
                    TextInput::make('link')
                        ->label(__('admin.cms.field_link'))
                        ->maxLength(255)
                        ->hidden(! $definition->itemsUseLink)
                        ->dehydrated($definition->itemsUseLink),
                    // The icon-name input is only for sections that draw a
                    // card's mark from the icon set the site ships. A section
                    // whose rows carry icon artwork instead — an upload per
                    // row (ICON_UPLOAD) or a single replacement
                    // (ICON_IMAGE) — has none, and nor do slider sections
                    // whose slides never had one (BACKGROUND_IMAGE). A
                    // section that declares the icons its design can draw
                    // offers them as a select, so a row can never name an icon
                    // the frontend has no artwork for; the others keep the free
                    // slug they were written with. Not dehydrated when hidden,
                    // so a stored slug is left as it is rather than overwritten
                    // with null.
                    self::iconField($definition)
                        ->label(__('admin.cms.field_icon'))
                        ->hidden(! self::usesIconSlug($definition))
                        ->dehydrated(self::usesIconSlug($definition)),
                    Select::make('status')
                        ->label(__('admin.cms.field_status'))
                        ->options([
                            ContentStatus::Draft->value => __('admin.cms.status_draft'),
                            ContentStatus::Published->value => __('admin.cms.status_published'),
                            ContentStatus::Archived->value => __('admin.cms.status_archived'),
                        ])
                        ->required()
                        ->default(ContentStatus::Published->value),
                ]),
            ])
            ->columnSpanFull();
    }

    /**
     * Every per-language field a row carries — its title and description,
     * plus whichever extras the section declares (subtitle, value, bullet
     * list). Laid out either as one tab per public locale (`$localeTabs`)
     * or, as before, as one field per language side by side.
     *
     * @return list<mixed>
     */
    private static function translatableFields(ContentSectionDefinition $definition, bool $localeTabs): array
    {
        if (! $localeTabs) {
            return [
                Grid::make(2)->schema([
                    TextInput::make('title.en')
                        ->label(__('admin.cms.field_title_en'))
                        ->maxLength(255),
                    TextInput::make('title.ar')
                        ->label(__('admin.cms.field_title_ar'))
                        ->maxLength(255),
                    ...self::subtitleFields($definition),
                    ...self::valueFields($definition),
                    Textarea::make('description.en')
                        ->label(__('admin.cms.field_description_en'))
                        ->rows(3)
                        ->maxLength(2000),
                    Textarea::make('description.ar')
                        ->label(__('admin.cms.field_description_ar'))
                        ->rows(3)
                        ->maxLength(2000),
                ]),
                ...self::pointsFields($definition),
            ];
        }

        return [
            LocaleTabs::make(
                'section_item_locales',
                fn (string $locale): array => self::localeFields($definition, $locale),
            ),
        ];
    }

    /**
     * One language's inputs for a row. The language is named by the tab and
     * repeated in each field's validation attribute, so an error raised in a
     * tab the admin is not looking at still says which language it belongs
     * to.
     *
     * @return list<mixed>
     */
    private static function localeFields(ContentSectionDefinition $definition, string $locale): array
    {
        $language = PublicLocales::nativeName($locale);

        $fields = [
            TextInput::make("title.{$locale}")
                ->label(__('admin.cms.field_title'))
                ->validationAttribute(__('admin.cms.field_title')." ({$language})")
                ->maxLength(255),
        ];

        if ($definition->hasItemField(ContentItemFields::SUBTITLE)) {
            $fields[] = TextInput::make("data.subtitle.{$locale}")
                ->label(__('admin.cms.field_subtitle'))
                ->validationAttribute(__('admin.cms.field_subtitle')." ({$language})")
                ->maxLength(255);
        }

        if ($definition->hasItemField(ContentItemFields::VALUE)) {
            $fields[] = TextInput::make("data.value.{$locale}")
                ->label(__('admin.cms.field_value'))
                ->helperText(__('admin.cms.field_value_helper'))
                ->validationAttribute(__('admin.cms.field_value')." ({$language})")
                ->maxLength(50);
        }

        $fields[] = Textarea::make("description.{$locale}")
            ->label(__('admin.cms.field_description'))
            ->validationAttribute(__('admin.cms.field_description')." ({$language})")
            ->rows(3)
            ->maxLength(2000);

        if ($definition->hasItemField(ContentItemFields::POINTS)) {
            $fields[] = TextInput::make("data.points_label.{$locale}")
                ->label(__('admin.cms.field_points_label'))
                ->validationAttribute(__('admin.cms.field_points_label')." ({$language})")
                ->maxLength(255);

            // The bullet list itself is one shared, ordered list: each tab
            // edits the same rows in its own language, so adding a bullet in
            // one language adds it to all of them rather than forking the
            // list per language.
            $fields[] = Repeater::make('data.points')
                ->label(__('admin.cms.field_points'))
                ->reorderable()
                ->defaultItems(0)
                ->addActionLabel(__('admin.cms.field_points_add'))
                ->itemLabel(fn (array $state): ?string => self::firstFilledTranslation($state))
                ->schema([
                    TextInput::make($locale)
                        ->label(__('admin.cms.field_point'))
                        ->validationAttribute(__('admin.cms.field_point')." ({$language})")
                        ->maxLength(255),
                ])
                ->columnSpanFull();
        }

        return $fields;
    }

    /** A bullet's label in whichever language it has been written in, preferring the admin's own. */
    private static function firstFilledTranslation(array $state): ?string
    {
        foreach ([app()->getLocale(), ...PublicLocales::stored()] as $locale) {
            if (filled($state[$locale] ?? null)) {
                return $state[$locale];
            }
        }

        return null;
    }

    /**
     * Bilingual `data.subtitle` for sections flagged with the `subtitle` item
     * field (the working-process step's "Understanding Your Vision" line).
     *
     * @return list<TextInput>
     */
    private static function subtitleFields(ContentSectionDefinition $definition): array
    {
        if (! $definition->hasItemField(ContentItemFields::SUBTITLE)) {
            return [];
        }

        return [
            TextInput::make('data.subtitle.en')
                ->label(__('admin.cms.field_subtitle_en'))
                ->maxLength(255),
            TextInput::make('data.subtitle.ar')
                ->label(__('admin.cms.field_subtitle_ar'))
                ->maxLength(255),
        ];
    }

    /**
     * Bilingual `data.value` for sections flagged with the `value` item field
     * (the About Us stat card's "150+" figure, shown next to the row's
     * `title` label).
     *
     * @return list<TextInput>
     */
    private static function valueFields(ContentSectionDefinition $definition): array
    {
        if (! $definition->hasItemField(ContentItemFields::VALUE)) {
            return [];
        }

        return [
            TextInput::make('data.value.en')
                ->label(__('admin.cms.field_value_en'))
                ->helperText(__('admin.cms.field_value_helper'))
                ->maxLength(50),
            TextInput::make('data.value.ar')
                ->label(__('admin.cms.field_value_ar'))
                ->helperText(__('admin.cms.field_value_helper'))
                ->maxLength(50),
        ];
    }

    /**
     * The bullet list for sections flagged with the `points` item field: a
     * bilingual lead-in label (`data.points_label`, e.g. "During this stage,
     * we:") and a reorderable nested repeater of bilingual bullet points
     * (`data.points`, a list of {en, ar}). Nested inside the row, so the
     * admin adds/removes/reorders bullets without leaving the step.
     *
     * @return list<Grid|Repeater>
     */
    private static function pointsFields(ContentSectionDefinition $definition): array
    {
        if (! $definition->hasItemField(ContentItemFields::POINTS)) {
            return [];
        }

        return [
            Grid::make(2)->schema([
                TextInput::make('data.points_label.en')
                    ->label(__('admin.cms.field_points_label_en'))
                    ->maxLength(255),
                TextInput::make('data.points_label.ar')
                    ->label(__('admin.cms.field_points_label_ar'))
                    ->maxLength(255),
            ]),
            Repeater::make('data.points')
                ->label(__('admin.cms.field_points'))
                ->reorderable()
                ->defaultItems(0)
                ->addActionLabel(__('admin.cms.field_points_add'))
                ->itemLabel(fn (array $state): ?string => $state['en'] ?? $state['ar'] ?? null)
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('en')
                            ->label(__('admin.cms.field_point_en'))
                            ->maxLength(255),
                        TextInput::make('ar')
                            ->label(__('admin.cms.field_point_ar'))
                            ->maxLength(255),
                    ]),
                ])
                ->columnSpanFull(),
        ];
    }

    /**
     * The row's icon input: a select over the slugs the section declares
     * (ContentSectionDefinition::$itemIconOptions), or the free-text slug for
     * a section that declares none. `selectablePlaceholder` keeps "no icon" a
     * real choice for a list whose rows are not all illustrated.
     */
    private static function iconField(ContentSectionDefinition $definition): TextInput|Select
    {
        if (! $definition->hasItemIconOptions()) {
            return TextInput::make('icon')->maxLength(100);
        }

        return Select::make('icon')
            ->options($definition->itemIconOptions)
            ->searchable()
            ->native(false)
            ->placeholder(__('admin.cms.field_icon_none'));
    }

    private static function usesIconImage(ContentSectionDefinition $definition): bool
    {
        return $definition->hasItemField(ContentItemFields::ICON_IMAGE);
    }

    private static function usesIconImageActive(ContentSectionDefinition $definition): bool
    {
        return $definition->hasItemField(ContentItemFields::ICON_IMAGE_ACTIVE);
    }

    private static function usesBackgroundImage(ContentSectionDefinition $definition): bool
    {
        return $definition->hasItemField(ContentItemFields::BACKGROUND_IMAGE);
    }

    private static function usesIconUpload(ContentSectionDefinition $definition): bool
    {
        return $definition->hasItemField(ContentItemFields::ICON_UPLOAD);
    }

    private static function usesIconUploadDark(ContentSectionDefinition $definition): bool
    {
        return $definition->hasItemField(ContentItemFields::ICON_UPLOAD_DARK);
    }

    /**
     * A section offers an icon NAME only where the card's mark is still one
     * of the icons the site itself draws. Every section whose rows carry
     * their own artwork has no use for one: ICON_UPLOAD rows are drawn from
     * the uploaded file alone (the frontend no longer falls back to a slug,
     * and every seeded card ships with the file its old slug stood for),
     * ICON_IMAGE replaces the icon outright, and slide sections
     * (BACKGROUND_IMAGE) never had an icon.
     *
     * A slug stored before the uploads existed is left in the column — the
     * field is hidden, not dehydrated — so nothing is lost by hiding it.
     */
    private static function usesIconSlug(ContentSectionDefinition $definition): bool
    {
        return $definition->itemsHaveIcon()
            && ! self::usesIconUpload($definition)
            && ! self::usesIconImage($definition)
            && ! self::usesBackgroundImage($definition);
    }

    /**
     * The optional per-row icon artwork for sections flagged with the
     * `icon_upload` item field: one file for the light theme in the row's
     * `icon_image` collection and, where the section also declares
     * `icon_upload_dark`, one for the dark theme in `icon_image_dark`.
     *
     * The light file is the card's mark: these sections offer no icon name
     * beside it, and the seeders ship one file per card so an existing card
     * is never left blank. The dark file stays optional — a row with only
     * the light file uses it in both themes rather than vanishing in one.
     * Each binds to its own single-file collection, so replacing or clearing
     * one never touches the other or the row's photo.
     *
     * The limits are the icon ones (config/media.php `icon_mime_types` /
     * `max_icon_size_kb`), not the generic image ones: the design draws
     * these at around 30px, and SVG is accepted because every uploaded SVG
     * is sanitized before it can be served — see SanitizeUploadedSvg.
     *
     * @return list<SpatieMediaLibraryFileUpload|Grid>
     */
    private static function iconUploadFields(ContentSectionDefinition $definition): array
    {
        if (! self::usesIconUpload($definition)) {
            return [];
        }

        if (! self::usesIconUploadDark($definition)) {
            return [
                self::iconUpload('icon_image')
                    ->label(__('admin.cms.field_icon_upload'))
                    ->helperText(__('admin.cms.field_icon_upload_helper'))
                    ->columnSpanFull(),
            ];
        }

        return [
            Grid::make(['default' => 1, 'md' => 2])->schema([
                self::iconUpload('icon_image')
                    ->label(__('admin.cms.field_icon_upload'))
                    ->helperText(__('admin.cms.field_icon_upload_helper')),
                self::iconUpload('icon_image_dark')
                    ->label(__('admin.cms.field_icon_upload_dark'))
                    ->helperText(__('admin.cms.field_icon_upload_dark_helper')),
            ]),
        ];
    }

    /**
     * One icon slot bound to the row's media collection of the same name.
     *
     * Not `->image()`: Filament's image mode runs the file through its
     * client-side image editor/preview pipeline, which an SVG has no raster
     * dimensions for. The accepted types are stated explicitly instead, and
     * the size cap is the icon one rather than the 5MB photo allowance.
     */
    private static function iconUpload(string $collection): SpatieMediaLibraryFileUpload
    {
        return SpatieMediaLibraryFileUpload::make($collection)
            ->collection($collection)
            ->acceptedFileTypes(config('media.icon_mime_types', []))
            ->maxSize(config('media.max_icon_size_kb', 512));
    }

    /**
     * The row's `image` upload, for a list whose design draws a photo per
     * row — and, for slider sections flagged with the `background_image`
     * item field, the slide's `background_image` upload
     * next to it (two columns on md+, stacked on small screens). Each binds
     * to its own single-file media collection on the row, so replacing or
     * clearing one never touches the other, and both inherit the shared
     * image MIME/size limits from config/media.php.
     *
     * @return list<SpatieMediaLibraryFileUpload|Grid>
     */
    private static function imageFields(ContentSectionDefinition $definition): array
    {
        if (! $definition->itemsUseImage) {
            return [];
        }

        if (! self::usesBackgroundImage($definition)) {
            return [
                self::imageUpload('image')
                    ->label(self::usesIconImage($definition) ? __('admin.cms.field_content_image') : __('admin.cms.field_image'))
                    ->columnSpanFull(),
            ];
        }

        return [
            Grid::make(['default' => 1, 'md' => 2])->schema([
                self::imageUpload('image')
                    ->label(__('admin.cms.field_slide_foreground_image'))
                    ->helperText(__('admin.cms.field_slide_foreground_image_helper')),
                self::imageUpload('background_image')
                    ->label(__('admin.cms.field_slide_background_image'))
                    ->helperText(__('admin.cms.field_slide_background_image_helper')),
            ]),
        ];
    }

    /** One image slot bound to the row's media collection of the same name, under the shared image validation. */
    private static function imageUpload(string $collection): SpatieMediaLibraryFileUpload
    {
        return SpatieMediaLibraryFileUpload::make($collection)
            ->collection($collection)
            ->image()
            ->acceptedFileTypes(config('media.image_mime_types', []))
            ->maxSize(config('media.max_image_size_kb', 5 * 1024));
    }

    /**
     * The small clickable icon for sections flagged with the `icon_image`
     * item field — its own `icon_image` media collection on the row, kept
     * apart from the row's large `image` illustration so replacing one never
     * touches the other.
     *
     * Sections that also declare `icon_image_active` (the Home working-
     * process steps) get the icon's active/selected state as a second upload
     * next to it (two columns on md+, stacked on small screens), bound to the
     * row's `icon_image_active` collection under the same image rules, so
     * uploading one state never touches the other and rows saved before the
     * field existed simply show an empty active slot.
     *
     * @return list<SpatieMediaLibraryFileUpload|Grid>
     */
    private static function iconImageField(ContentSectionDefinition $definition): array
    {
        if (! self::usesIconImage($definition)) {
            return [];
        }

        if (! self::usesIconImageActive($definition)) {
            return [
                self::imageUpload('icon_image')
                    ->label(__('admin.cms.field_icon_image'))
                    ->helperText(__('admin.cms.field_icon_image_helper'))
                    ->columnSpanFull(),
            ];
        }

        return [
            Grid::make(['default' => 1, 'md' => 2])->schema([
                self::imageUpload('icon_image')
                    ->label(__('admin.cms.field_icon_image_inactive'))
                    ->helperText(__('admin.cms.field_icon_image_inactive_helper')),
                self::imageUpload('icon_image_active')
                    ->label(__('admin.cms.field_icon_image_active'))
                    ->helperText(__('admin.cms.field_icon_image_active_helper')),
            ]),
        ];
    }

    /** Collapsed rows are identified by their English title, falling back to Arabic. */
    private static function itemLabel(array $state, string $locale): ?string
    {
        $title = $state['title'] ?? null;

        if (! is_array($title)) {
            return null;
        }

        $preferred = $title[$locale] ?? null;

        return filled($preferred) ? $preferred : ($title['en'] ?? $title['ar'] ?? null);
    }
}
