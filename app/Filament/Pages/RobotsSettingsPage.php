<?php

namespace App\Filament\Pages;

use App\Enums\SettingValueType;
use App\Http\Controllers\SitemapController;
use App\Models\Setting;
use App\Support\Localization\PublicLocales;
use App\Support\Seo\SitemapContents;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page as BasePage;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The crawler-facing settings screen: a read-only report on /sitemap.xml and
 * the editor for the public /robots.txt body.
 *
 * The sitemap has no editable body of its own — it is generated entirely from
 * each page's SEO settings, and deliberately stays that way: an administrator
 * who could hand-edit the XML could publish a URL that does not exist or hide
 * one that does, and nothing would reconcile it with the pages again. What
 * they do need is to see what it currently holds and to force it to catch up,
 * which is what the panel above the editor offers.
 *
 * The report reads SitemapContents — the same object the public endpoint
 * renders — so what is shown here is what is served, never a second
 * calculation that could drift from it.
 *
 * The body is stored as a single non-public `settings` row created on first
 * save. Nothing needs to be seeded: with no row at all, /robots.txt serves
 * SitemapController::DEFAULT_ROBOTS_BODY, and this form opens on that same
 * default. The "Sitemap:" directive is never part of the stored body — it is
 * appended at serve time from the configured public host.
 *
 * @property-read Schema $form
 */
class RobotsSettingsPage extends BasePage
{
    protected string $view = 'filament.pages.robots-settings-page';

    protected static ?string $slug = 'sitemap-robots-settings';

    protected static bool $shouldRegisterNavigation = false;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth('admin')->check() && auth('admin')->user()?->hasPermissionTo('content.view');
    }

    public function canUpdate(): bool
    {
        return (bool) auth('admin')->user()?->hasPermissionTo('content.update');
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.cms.sitemap_robots_settings_title');
    }

    public function getSubheading(): ?string
    {
        return __('admin.cms.sitemap_robots_settings_description');
    }

    public function mount(): void
    {
        $this->form->fill([
            'robots_body' => $this->storedBody() ?? SitemapController::DEFAULT_ROBOTS_BODY,
            'confirm_disallow_all' => false,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components($this->fieldComponents())
            ->columns(1)
            ->statePath('data');
    }

    public function save(): void
    {
        if (! $this->canUpdate()) {
            Notification::make()->title(__('admin.cms.sitemap_robots_unauthorized'))->danger()->send();

            return;
        }

        $state = $this->form->getState();
        $body = trim((string) ($state['robots_body'] ?? ''));

        if ($body === '') {
            $body = SitemapController::DEFAULT_ROBOTS_BODY;
        }

        // Blocking every crawler from the whole site is a legitimate but
        // catastrophic choice, so it takes a second, explicit confirmation.
        if ($this->blocksAllCrawlers($body) && ! (bool) ($state['confirm_disallow_all'] ?? false)) {
            Notification::make()->title(__('admin.cms.sitemap_robots_danger_warning'))->danger()->send();

            return;
        }

        Setting::query()->updateOrCreate(
            ['key' => SitemapController::ROBOTS_SETTING_KEY],
            [
                'value' => $body,
                'value_type' => SettingValueType::Text,
                'group' => 'seo',
                'is_public' => false,
            ],
        );

        SitemapContents::forget();

        activity('settings')
            ->causedBy(auth('admin')->user())
            ->log('robots_txt.updated');

        $this->form->fill([
            'robots_body' => $body,
            'confirm_disallow_all' => false,
        ]);

        Notification::make()->title(__('admin.cms.sitemap_robots_saved'))->success()->send();
    }

    /**
     * Drops the cached sitemap so the next crawler request rebuilds it from
     * the content as it stands now.
     *
     * Deliberately the only sitemap action: there is nothing to "generate" —
     * the file is produced on request — so forgetting the cache is the whole
     * of what an administrator can usefully do, and it cannot damage
     * anything. The worst case is one slower request.
     */
    public function refreshSitemap(): void
    {
        if (! $this->canUpdate()) {
            Notification::make()->title(__('admin.cms.sitemap_unauthorized'))->danger()->send();

            return;
        }

        SitemapContents::forget();

        activity('settings')
            ->causedBy(auth('admin')->user())
            ->log('sitemap.cache_refreshed');

        Notification::make()->title(__('admin.cms.sitemap_refreshed'))->success()->send();
    }

    /**
     * What /sitemap.xml holds right now, for the read-only panel.
     *
     * Reads the same cache entry as the public XML. Publishing content or
     * refreshing the sitemap invalidates it, so counts match crawler output.
     *
     * @return array{
     *     contents: SitemapContents,
     *     url: string,
     *     is_cached: bool,
     *     cache_ttl_minutes: int,
     *     counts: array<string, int>,
     *     locales: array<string, int>,
     *     localized_urls: bool,
     *     language_count: int,
     * }
     */
    public function sitemapReport(): array
    {
        $contents = SitemapContents::cached();

        return [
            'contents' => $contents,
            'url' => SitemapController::sitemapUrl(),
            'is_cached' => SitemapContents::isCached(),
            'cache_ttl_minutes' => (int) round(((int) config('seo.sitemap_cache_ttl')) / 60),
            'counts' => $contents->countsBySource(),
            'locales' => $contents->countsByLocale(),
            'localized_urls' => (bool) config('seo.localized_urls'),
            'language_count' => count(PublicLocales::all()),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label(__('admin.access_management.save'))
                ->icon('heroicon-o-check')
                ->action('save')
                ->color('primary')
                ->visible(fn (): bool => $this->canUpdate()),

            Action::make('refreshSitemap')
                ->label(__('admin.cms.sitemap_refresh_action'))
                ->icon('heroicon-o-arrow-path')
                ->action('refreshSitemap')
                ->color('gray')
                ->visible(fn (): bool => $this->canUpdate()),
        ];
    }

    /** Exactly what /robots.txt would serve for the body currently in the form. */
    public function fullRobotsTxt(string $body): string
    {
        $body = trim($body) !== '' ? trim($body) : SitemapController::DEFAULT_ROBOTS_BODY;

        return $body."\n\nSitemap: ".SitemapController::sitemapUrl();
    }

    /** True when the rules would block every crawler from the entire site. */
    public function blocksAllCrawlers(string $body): bool
    {
        return (bool) preg_match('/User-agent:\s*\*\s*[\r\n]+\s*Disallow:\s*\/\s*($|[\r\n])/i', trim($body)."\n");
    }

    private function storedBody(): ?string
    {
        $value = Setting::query()->where('key', SitemapController::ROBOTS_SETTING_KEY)->value('value');

        return filled($value) ? (string) $value : null;
    }

    /** @return array<int, Component> */
    private function fieldComponents(): array
    {
        $editable = $this->canUpdate();

        return [
            Textarea::make('robots_body')
                ->label(__('admin.cms.sitemap_robots_field_body'))
                ->helperText(__('admin.cms.sitemap_robots_field_body_helper'))
                ->rows(8)
                ->required()
                ->live(onBlur: true)
                ->disabled(! $editable)
                ->dehydrated($editable)
                ->columnSpanFull(),

            Toggle::make('confirm_disallow_all')
                ->label(__('admin.cms.sitemap_robots_field_confirm_disallow_all'))
                ->visible(fn (Get $get): bool => $this->blocksAllCrawlers((string) ($get('robots_body') ?? '')))
                ->live()
                ->dehydrated($editable)
                ->columnSpanFull(),

            TextEntry::make('robots_preview')
                ->label(__('admin.cms.sitemap_robots_preview_label'))
                ->state(fn (Get $get): string => $this->fullRobotsTxt((string) ($get('robots_body') ?? '')))
                ->columnSpanFull(),
        ];
    }
}
