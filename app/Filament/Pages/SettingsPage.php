<?php

namespace App\Filament\Pages;

use App\Enums\SettingValueType;
use App\Models\Setting;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * @property-read Schema $form
 */
class SettingsPage extends Page
{
    protected string $view = 'filament.pages.settings-page';

    protected static ?string $slug = 'settings';

    protected static ?int $navigationSort = 8;

    /** @var array<string, mixed> */
    public ?array $data = [];

    /** Preferred display order for group tabs. */
    private const GROUP_ORDER = ['general', 'footer', 'social'];

    /**
     * Groups no longer rendered as tabs here — their Setting rows remain in
     * the database untouched. Home page content is now managed exclusively
     * through Website Content → Home Page → page_sections, and the contact
     * block (phone numbers, office address, working hours, map link) was
     * retired altogether: no page on the site displayed it any more, so its
     * inputs, its API fields and its frontend readers are gone with the tab.
     * The rows are left where they are rather than dropped, so nothing an
     * administrator typed is destroyed by this release.
     *
     * The email addresses and the social links are NOT part of this: they
     * live in the `general` and `social` groups and are still edited here.
     */
    private const HIDDEN_GROUPS = ['home', 'contact'];

    /**
     * Settings defined here in code rather than by a CmsSeeder row. Their
     * input is rendered even when no `settings` row carries the key yet, a
     * missing value reads as empty, and the row is only created the first
     * time an admin saves a real value for it (see save()) — no seeder or
     * data migration has to run for the field to show up after a deploy.
     *
     * `is_public` is part of the definition because it decides whether the
     * row is published by the public settings API, not whether it is editable
     * here: a private setting is still rendered on this page (see
     * getSettings()).
     *
     * @var array<string, array{value_type: SettingValueType, group: string, is_public: bool, description: string}>
     */
    private const CODE_DEFINED_SETTINGS = [
        'site_logo_dark' => [
            'value_type' => SettingValueType::Image,
            'group' => 'general',
            'is_public' => true,
            'description' => 'Logo shown in the header and footer in dark mode',
        ],
    ];

    /**
     * Settings edited as a pair of English/Arabic inputs and stored as
     * {"en", "ar"} JSON. Keyed by setting key, valued by the lang keys of
     * the two input labels. Image settings listed here render a pair of
     * uploads and keep their Image type (see makeField() and save()).
     *
     * Empty since the office address — the only setting that was ever edited
     * this way — was retired with the Contact Info tab. The mechanism is
     * kept because it is generic and because save() still has to carry a
     * stored {"en","ar"} row through unchanged; adding a key here is all it
     * takes to edit the next one bilingually.
     *
     * The logos are deliberately not here: a brand mark is one file, the
     * same in every language. The site has two of them because it has a
     * light and a dark theme — `site_logo` and `site_logo_dark` — not
     * because it has two languages.
     *
     * @var array<string, array{en: string, ar: string}>
     */
    private const BILINGUAL_SETTINGS = [];

    public static function getNavigationLabel(): string
    {
        return __('admin.cms.settings_navigation_label');
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return Heroicon::OutlinedCog8Tooth;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.cms.navigation_group_settings');
    }

    public static function getSettingLabel(string $key): string
    {
        $transKey = "admin.cms.settings_keys.{$key}";
        $translated = __($transKey);

        return $translated !== $transKey ? $translated : Str::headline($key);
    }

    public static function canAccess(): bool
    {
        return auth('admin')->check() && auth('admin')->user()?->hasPermissionTo('settings.view');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.cms.settings_title');
    }

    public function mount(): void
    {
        $this->form->fill(
            $this->getSettings()
                ->reject(fn (Setting $setting): bool => in_array($setting->group, self::HIDDEN_GROUPS, true))
                ->mapWithKeys(fn (Setting $setting): array => [$this->statePath($setting) => $this->castValueForForm($setting)])
                ->all()
        );
    }

    /**
     * Public rows from the database, plus an unsaved placeholder for every
     * code-defined setting that has no row yet, so the form always has one
     * Setting per input to build from.
     *
     * Code-defined keys are loaded whatever their `is_public` flag: a setting
     * the public API deliberately does not publish still has to prefill its
     * input here with the value already saved, instead of looking empty and
     * being re-created on every save.
     *
     * @return Collection<int, Setting>
     */
    public function getSettings(): Collection
    {
        $settings = Setting::query()
            ->where(fn (Builder $query): Builder => $query
                ->where('is_public', true)
                ->orWhereIn('key', array_keys(self::CODE_DEFINED_SETTINGS)))
            ->orderBy('group')
            ->orderBy('key')
            ->get();

        foreach (self::CODE_DEFINED_SETTINGS as $key => $definition) {
            if ($settings->contains('key', $key)) {
                continue;
            }

            $settings->push(new Setting([...$definition, 'key' => $key, 'value' => null]));
        }

        return $settings->sortBy([['group', 'asc'], ['key', 'asc']])->values();
    }

    /** @return array<string, Collection<int, Setting>> */
    public function getGroupedSettings(): array
    {
        $grouped = $this->getSettings()
            ->reject(fn (Setting $setting): bool => in_array($setting->group, self::HIDDEN_GROUPS, true))
            ->groupBy('group')
            ->all();

        $ordered = [];
        foreach (self::GROUP_ORDER as $group) {
            if (isset($grouped[$group])) {
                $ordered[$group] = $grouped[$group];
            }
        }

        foreach ($grouped as $group => $settings) {
            if (! isset($ordered[$group])) {
                $ordered[$group] = $settings;
            }
        }

        return $ordered;
    }

    public function form(Schema $schema): Schema
    {
        $tabs = [];

        foreach ($this->getGroupedSettings() as $group => $settings) {
            // Render full-width fields (e.g. image and document uploads) first
            // so they sit on their own row at the top, then let the remaining
            // text fields flow cleanly into the 2-column grid below.
            $ordered = $settings
                ->sortBy(fn (Setting $setting): int => in_array($setting->value_type, [SettingValueType::Image, SettingValueType::File], true) ? 0 : 1)
                ->values();

            $tabs[] = Tab::make($this->getGroupLabel($group))
                ->schema($ordered->map(fn (Setting $setting): Component => $this->makeField($setting))->all())
                ->columns(2);
        }

        return $schema
            ->components([
                Tabs::make('settingsGroups')
                    ->tabs($tabs)
                    ->columnSpanFull(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        if (! auth('admin')->user()?->hasPermissionTo('settings.update')) {
            Notification::make()->title('Unauthorized')->danger()->send();

            return;
        }

        $state = $this->form->getState();

        foreach ($this->getSettings() as $setting) {
            $key = $this->statePath($setting);

            if (! array_key_exists($key, $state)) {
                continue;
            }

            $value = $state[$key];

            if ($setting->value_type === SettingValueType::Boolean) {
                $value = $value ? '1' : '0';
            }

            if ($this->isBilingual($setting)) {
                // Both inputs blank encodes to null so, like every other
                // code-defined setting, an untouched form never inserts a row.
                $value = $this->encodeBilingualValue(is_array($value) ? $value : []);
            } elseif ($setting->value_type === SettingValueType::Json && is_array($value)) {
                $value = json_encode(array_values($value), JSON_THROW_ON_ERROR);
            }

            $previous = $setting->value;

            // A production row may still be typed String from before its key
            // became bilingual; its first save also converts the type, so a
            // JSON value is never left under a non-JSON setting type. Image
            // settings keep their Image type — it is what makes the public
            // API publish the localized path as a URL.
            $typeChanged = $setting->exists
                && $this->isBilingual($setting)
                && ! in_array($setting->value_type, [SettingValueType::Json, SettingValueType::Image], true);

            // An unchanged field must not touch the row at all — otherwise
            // every save bumps updated_at on every setting and writes an
            // activity entry for a change that never happened.
            if ((string) $previous === (string) $value && ! $typeChanged) {
                continue;
            }

            // A code-defined setting has no row until an admin first saves a
            // value for it; the row is created here with the metadata from
            // CODE_DEFINED_SETTINGS. Leaving the input empty never inserts
            // an empty row.
            if ($setting->exists) {
                $setting->update($typeChanged
                    ? ['value' => (string) $value, 'value_type' => SettingValueType::Json]
                    : ['value' => (string) $value]);
            } else {
                Setting::query()->updateOrCreate(
                    ['key' => $setting->key],
                    [...self::CODE_DEFINED_SETTINGS[$setting->key], 'value' => (string) $value],
                );
            }

            // No performedOn(): the enforced morph map has no alias for a
            // Setting, and the key in the properties identifies the row more
            // usefully than its id would.
            activity('settings')
                ->causedBy(auth('admin')->user())
                ->withProperties([
                    'key' => $setting->key,
                    'old_value' => $previous,
                    'new_value' => (string) $value,
                ])
                ->log('website_settings.updated');
        }

        Notification::make()
            ->title(__('admin.cms.settings_saved'))
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label(__('admin.access_management.save'))
                ->icon('heroicon-o-check')
                ->action('save')
                ->color('primary')
                ->visible(fn (): bool => (bool) auth('admin')->user()?->hasPermissionTo('settings.update')),
        ];
    }

    private function getGroupLabel(string $group): string
    {
        return match ($group) {
            'general' => __('admin.cms.settings_group_general'),
            'home' => __('admin.cms.settings_group_home'),
            'footer' => __('admin.cms.settings_group_footer'),
            'social' => __('admin.cms.settings_group_social'),
            default => ucfirst($group),
        };
    }

    /**
     * Code-defined settings are addressed by key so their input keeps the
     * same state path before and after the row is first created; seeded
     * rows keep their id-based path.
     */
    private function statePath(Setting $setting): string
    {
        return array_key_exists($setting->key, self::CODE_DEFINED_SETTINGS)
            ? "setting_{$setting->key}"
            : "setting_{$setting->id}";
    }

    private function castValueForForm(Setting $setting): mixed
    {
        if ($setting->value_type === SettingValueType::Boolean) {
            return in_array($setting->value, ['1', 'true'], true);
        }

        if ($this->isBilingual($setting)) {
            return $this->decodeBilingualValue($setting->value);
        }

        // An image row written before its key stopped being bilingual still
        // holds {"en", "ar"} JSON; read the path out of it so the upload
        // prefills with the logo already in use instead of looking empty.
        if ($setting->value_type === SettingValueType::Image) {
            return $setting->localizedImagePath();
        }

        return $setting->value;
    }

    private function isBilingual(Setting $setting): bool
    {
        return array_key_exists($setting->key, self::BILINGUAL_SETTINGS);
    }

    /**
     * Bilingual settings are stored as {"en", "ar"} JSON like the footer
     * copy. A production row still holding the plain string it was seeded
     * with before the key became bilingual is read as the English value, so
     * the first save carries it over instead of dropping it — no seeder or
     * data migration is needed after a deploy.
     *
     * @return array{en: ?string, ar: ?string}
     */
    private function decodeBilingualValue(?string $value): array
    {
        $decoded = json_decode((string) $value, true);

        if (is_array($decoded)) {
            return [
                'en' => is_string($decoded['en'] ?? null) ? $decoded['en'] : null,
                'ar' => is_string($decoded['ar'] ?? null) ? $decoded['ar'] : null,
            ];
        }

        return ['en' => filled($value) ? $value : null, 'ar' => null];
    }

    /**
     * A blank locale is stored as null so the public API falls back to the
     * other language rather than showing an empty value; both blank is no
     * value at all.
     *
     * @param  array<string, mixed>  $value
     */
    private function encodeBilingualValue(array $value): ?string
    {
        $encoded = [
            'en' => filled($value['en'] ?? null) ? (string) $value['en'] : null,
            'ar' => filled($value['ar'] ?? null) ? (string) $value['ar'] : null,
        ];

        if ($encoded['en'] === null && $encoded['ar'] === null) {
            return null;
        }

        return json_encode($encoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function makeField(Setting $setting): Component
    {
        $statePath = $this->statePath($setting);
        $label = static::getSettingLabel($setting->key);
        $helperText = $setting->description;

        if ($this->isBilingual($setting)) {
            $labels = self::BILINGUAL_SETTINGS[$setting->key];

            if ($setting->value_type === SettingValueType::Image) {
                return Grid::make(2)
                    ->schema([
                        $this->makeImageField("{$statePath}.en", __($labels['en']), $helperText),
                        $this->makeImageField("{$statePath}.ar", __($labels['ar']), null),
                    ])
                    ->columnSpanFull();
            }

            return Grid::make(2)
                ->schema([
                    TextInput::make("{$statePath}.en")
                        ->label(__($labels['en']))
                        ->helperText($helperText)
                        ->maxLength(255),
                    TextInput::make("{$statePath}.ar")
                        ->label(__($labels['ar']))
                        ->extraInputAttributes(['dir' => 'rtl'])
                        ->maxLength(255),
                ])
                ->columnSpanFull();
        }

        return match ($setting->value_type) {
            SettingValueType::Boolean => Toggle::make($statePath)
                ->label($label)
                ->helperText($helperText),

            SettingValueType::Text, SettingValueType::Json => Textarea::make($statePath)
                ->label($label)
                ->helperText($helperText)
                ->rows(4)
                ->columnSpanFull(),

            SettingValueType::Integer => TextInput::make($statePath)
                ->label($label)
                ->helperText($helperText)
                ->numeric(),

            SettingValueType::Decimal => TextInput::make($statePath)
                ->label($label)
                ->helperText($helperText)
                ->numeric()
                ->step('0.01'),

            SettingValueType::Image => $this->makeImageField($statePath, $label, $helperText)
                ->columnSpanFull(),

            default => $this->makeStringField($statePath, $label, $helperText, $setting->key),
        };
    }

    private function makeImageField(string $statePath, string $label, ?string $helperText): FileUpload
    {
        return FileUpload::make($statePath)
            ->label($label)
            ->helperText($helperText)
            ->image()
            ->disk('filament_public')
            ->visibility('public')
            ->directory('settings')
            ->acceptedFileTypes(config('media.image_mime_types', []))
            ->maxSize(2 * 1024)
            ->imagePreviewHeight('80');
    }

    private function makeStringField(string $statePath, string $label, ?string $helperText, string $key): TextInput
    {
        $field = TextInput::make($statePath)
            ->label($label)
            ->helperText($helperText);

        if (str_contains($key, 'email')) {
            return $field->email();
        }

        // Social links are content links (a wa.me URL, a "tel:" for WhatsApp,
        // a handle page…) and are stored as entered — no `url` rule.
        return $field;
    }
}
