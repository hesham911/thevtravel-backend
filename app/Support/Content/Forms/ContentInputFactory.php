<?php

namespace App\Support\Content\Forms;

use App\Support\Content\Definitions\ContentItemDefinition;
use App\Support\Content\Enums\ContentInputType;
use App\Support\Content\Validation\ContentInputValidationMapper;
use App\Support\Filament\Forms\ImageUpload;
use App\Support\Filament\Inputs\AdminInputs;
use App\Support\Localization\PublicLocales;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;

/**
 * Converts a ContentItemDefinition into a Filament component, delegating
 * the actual field construction to AdminInputs and attaching validation
 * rules from ContentInputValidationMapper. This is the only class that
 * should know how a Website Content item definition maps to a form field —
 * Website Content resources should call this instead of building Filament
 * components by hand.
 */
class ContentInputFactory
{
    /**
     * The side-by-side layout's languages: English and the starter kit's
     * Arabic. Deliberately not PublicLocales::all() — pages still on that
     * layout keep the two fields they were written with, and a page moves
     * to the full set of public content languages by opting into the
     * language tabs (PageContentDefinition::$localeTabs), which build their
     * fields from PublicLocales::content() instead.
     *
     * @var list<string>
     */
    private const DEFAULT_LOCALES = ['en', 'ar'];

    /** @var list<ContentInputType> Types that carry their own structure and are never a single translatable leaf. */
    private const STRUCTURAL_TYPES = [
        ContentInputType::Repeater,
        ContentInputType::Cta,
    ];

    /** @var list<ContentInputType> */
    private const MEDIA_TYPES = [
        ContentInputType::Image,
        ContentInputType::MultiImage,
        ContentInputType::File,
        ContentInputType::VideoUpload,
        ContentInputType::AudioUpload,
    ];

    public function __construct(
        private readonly ContentInputValidationMapper $validationMapper = new ContentInputValidationMapper,
    ) {}

    /**
     * @param  string  $basePath  State path the item's key is nested under, e.g. "data". Ignored for
     *                            media types, which bind directly to a Spatie media collection instead.
     */
    public function make(ContentItemDefinition $item, string $basePath = 'data'): Component
    {
        if (in_array($item->type, self::MEDIA_TYPES, true)) {
            return $this->applyMeta($item, $this->makeMedia($item));
        }

        $path = $this->path($basePath, $item->key);

        if ($item->type === ContentInputType::Repeater) {
            return $this->makeRepeater($item, $path);
        }

        if ($item->type === ContentInputType::Cta) {
            return $this->makeCta($item, $path);
        }

        if ($item->translatable) {
            return $this->makeTranslatable($item, $path);
        }

        return $this->applyMeta($item, $this->leaf($item, $path));
    }

    /**
     * One language's input for a translatable item, for the language-tab
     * layout (see LocaleTabs) — the same leaf `makeTranslatable()` would
     * render, but alone, labelled in the admin's own language rather than
     * carrying a "(English)" suffix, since the tab already names the
     * language. The validation attribute keeps that language in the error
     * message, so a failure in a tab the admin is not looking at still says
     * which one it came from.
     *
     * Items that are not translatable, and the structural types that are
     * never a single leaf, fall back to the ordinary shared input.
     */
    public function makeForLocale(ContentItemDefinition $item, string $locale, string $basePath = 'data'): Component
    {
        if (! $item->translatable || in_array($item->type, self::STRUCTURAL_TYPES, true) || in_array($item->type, self::MEDIA_TYPES, true)) {
            return $this->make($item, $basePath);
        }

        $path = $this->path($basePath, $item->key).".{$locale}";

        return $this->applyAdminMeta($item, $this->leaf($item, $path))
            ->validationAttribute($this->adminLabel($item).' ('.PublicLocales::nativeName($locale).')');
    }

    private function leaf(ContentItemDefinition $item, string $path): Field
    {
        $field = match ($item->type) {
            ContentInputType::ShortText => AdminInputs::shortText($path),
            ContentInputType::LongText => AdminInputs::longText($path),
            ContentInputType::RichText => $this->richText($item, $path),
            ContentInputType::Url, ContentInputType::VideoUrl => AdminInputs::url($path),
            ContentInputType::Email => AdminInputs::email($path),
            ContentInputType::Password => AdminInputs::password($path),
            ContentInputType::Phone => AdminInputs::shortText($path),
            ContentInputType::Integer => $this->integer($item, $path),
            ContentInputType::Decimal => $this->decimal($item, $path),
            ContentInputType::Money => AdminInputs::money($path),
            ContentInputType::Percentage => AdminInputs::percentage($path),
            ContentInputType::Boolean => AdminInputs::boolean($path),
            ContentInputType::CheckboxList => AdminInputs::checkboxList($path, $item->settings['options'] ?? []),
            ContentInputType::Radio => AdminInputs::radio($path, $item->settings['options'] ?? []),
            ContentInputType::Select => AdminInputs::select($path, $item->settings['options'] ?? []),
            ContentInputType::MultiSelect => AdminInputs::multiSelect($path, $item->settings['options'] ?? []),
            ContentInputType::Date => AdminInputs::date($path),
            ContentInputType::DateTime => AdminInputs::dateTime($path),
            ContentInputType::Time => AdminInputs::time($path),
            ContentInputType::Color => AdminInputs::color($path),
            ContentInputType::Icon => AdminInputs::icon($path),
            ContentInputType::KeyValue => AdminInputs::keyValue($path),
            ContentInputType::Hidden => AdminInputs::hidden($path),
            ContentInputType::Repeater, ContentInputType::Cta,
            ContentInputType::Image, ContentInputType::MultiImage,
            ContentInputType::File, ContentInputType::VideoUpload,
            ContentInputType::AudioUpload => throw new \LogicException(
                'Repeater, Cta, and media types are handled before reaching leaf().'
            ),
        };

        return $field->rules($this->validationMapper->rulesFor($item->type));
    }

    /**
     * A rich-text body. `settings['toolbar']` narrows the editor's toolbar to
     * the formatting the page that renders it actually allows — the legal
     * pages sanitize their HTML on the way out, so offering a button whose
     * markup would be stripped there would only invite an admin to format
     * something that silently disappears.
     *
     * @return RichEditor
     */
    private function richText(ContentItemDefinition $item, string $path): Field
    {
        $field = AdminInputs::richText($path);

        $toolbar = $item->settings['toolbar'] ?? null;

        if (is_array($toolbar)) {
            $field = $field->toolbarButtons($toolbar);
        }

        return $field;
    }

    /**
     * Filament's numeric inputs run their state through NumberStateCast,
     * which yields a float — so a whole number typed by the admin would be
     * stored in `data` as 30.0 and served as such. An Integer item is
     * dehydrated as a real PHP int instead (null stays null), so the public
     * API keeps the JSON integer a frontend expects. `settings['min']` and
     * `settings['default']` let an item bound / pre-fill the value (e.g. a
     * meeting duration that must be at least one minute) without a new
     * input type.
     */
    private function integer(ContentItemDefinition $item, string $path): Field
    {
        $field = AdminInputs::integer($path)
            ->dehydrateStateUsing(fn (mixed $state): ?int => filled($state) ? (int) $state : null);

        $min = $item->settings['min'] ?? null;

        if (is_numeric($min)) {
            $field = $field->minValue($min);
        }

        $default = $item->settings['default'] ?? null;

        if (is_numeric($default)) {
            $field = $field->default((int) $default);
        }

        return $field;
    }

    /**
     * AdminInputs::decimal() defaults to a 0.01 step, which the browser's
     * native number validation enforces — too coarse for values such as map
     * coordinates. `settings['step']` (e.g. 'any' or '0.000001') lets an item
     * override it without a new input type.
     */
    private function decimal(ContentItemDefinition $item, string $path): Field
    {
        $field = AdminInputs::decimal($path);

        $step = $item->settings['step'] ?? null;

        return is_string($step) || is_numeric($step) ? $field->step((string) $step) : $field;
    }

    /**
     * Media items bind directly to a Spatie media collection named after
     * the item key (or `settings['collection']` if overridden), matching
     * how PageSection::registerMediaCollections() already exposes
     * background/image/icon/gallery/video. Previews, replace, and remove
     * are provided natively by SpatieMediaLibraryFileUpload.
     */
    private function makeMedia(ContentItemDefinition $item): SpatieMediaLibraryFileUpload
    {
        $collection = $item->settings['collection'] ?? $item->key;

        $upload = SpatieMediaLibraryFileUpload::make($item->key)->collection($collection);

        return match ($item->type) {
            ContentInputType::Image => $upload->image()
                ->imagePreviewHeight(ImageUpload::PREVIEW_HEIGHT)
                ->acceptedFileTypes(config('media.image_mime_types', []))
                ->maxSize(config('media.max_image_size_kb', 5 * 1024))
                ->columnSpanFull(),
            ContentInputType::MultiImage => $upload->image()->multiple()->reorderable()
                ->panelLayout('grid')
                ->imagePreviewHeight(ImageUpload::PREVIEW_HEIGHT)
                ->acceptedFileTypes(config('media.image_mime_types', []))
                ->maxSize(config('media.max_image_size_kb', 5 * 1024))
                ->helperText(__('admin.cms.gallery_helper'))
                ->columnSpanFull(),
            ContentInputType::File => $upload
                ->acceptedFileTypes(config('media.document_mime_types', []))
                ->maxSize(config('media.max_document_size_kb', 10 * 1024))
                ->columnSpanFull(),
            ContentInputType::VideoUpload => $upload
                ->acceptedFileTypes(config('media.video_mime_types', []))
                ->maxSize(config('media.max_video_size_kb', 50 * 1024))
                ->columnSpanFull(),
            ContentInputType::AudioUpload => $upload
                ->acceptedFileTypes(config('media.audio_mime_types', []))
                ->maxSize(config('media.max_audio_size_kb', 20 * 1024))
                ->columnSpanFull(),
            default => $upload->columnSpanFull(),
        };
    }

    private function makeTranslatable(ContentItemDefinition $item, string $path): Component
    {
        $locales = $item->settings['locales'] ?? self::DEFAULT_LOCALES;

        $fields = array_map(
            fn (string $locale): Field => $this->applyMeta($item, $this->leaf($item, "{$path}.{$locale}"), $locale),
            $locales,
        );

        return Group::make($fields)->columns(min(count($fields), 2));
    }

    private function makeCta(ContentItemDefinition $item, string $path): Component
    {
        $locales = $item->settings['locales'] ?? self::DEFAULT_LOCALES;

        return AdminInputs::cta($path, $locales)
            ->extraAttributes(['data-content-key' => $item->key]);
    }

    private function makeRepeater(ContentItemDefinition $item, string $path): Component
    {
        $schema = array_map(
            fn (ContentItemDefinition $nested): Component => $this->make($nested, ''),
            $item->schema,
        );

        return AdminInputs::repeater($path, $schema)->label($item->labelEn);
    }

    /** The item's label in the admin panel's own language, for layouts that don't suffix the content language onto it. */
    private function adminLabel(ContentItemDefinition $item): string
    {
        return app()->getLocale() === 'ar' ? $item->labelAr : $item->labelEn;
    }

    /**
     * Label and help for the language-tab layout: both in the admin panel's
     * own language, since the tab — not the label — names the content
     * language. Shared with applyMeta() for everything after that.
     */
    private function applyAdminMeta(ContentItemDefinition $item, Field $field): Field
    {
        $inArabic = app()->getLocale() === 'ar';

        return $this->decorate(
            $item,
            $field,
            $this->adminLabel($item),
            $inArabic ? $item->helpAr : $item->helpEn,
        );
    }

    /**
     * `$locale` is the content language whose field this is, for the
     * side-by-side layout whose labels carry it ("Title (English)").
     */
    private function applyMeta(ContentItemDefinition $item, Field $field, ?string $locale = null): Field
    {
        return $this->decorate(
            $item,
            $field,
            $locale === 'ar' ? $item->labelAr : $item->labelEn,
            $locale === 'ar' ? $item->helpAr : $item->helpEn,
        );
    }

    private function decorate(ContentItemDefinition $item, Field $field, string $label, ?string $help): Field
    {
        $field = $field->label($label);

        if ($help !== null) {
            $field = $field->helperText($help);
        }

        if (is_int($item->columnSpan) || is_string($item->columnSpan)) {
            $field = $field->columnSpan($item->columnSpan);
        }

        return $field;
    }

    private function path(string $basePath, string $key): string
    {
        return $basePath === '' ? $key : "{$basePath}.{$key}";
    }
}
