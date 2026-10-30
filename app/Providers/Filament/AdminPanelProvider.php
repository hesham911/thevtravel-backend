<?php

namespace App\Providers\Filament;

use App\Filament\Pages\AccessManagementPage;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Http\Middleware\SetAdminLocale;
use App\Models\Setting;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->domain(config('app.admin_domain'))
            ->path('')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->brandLogo(fn (): ?string => $this->siteLogoUrl())
            ->brandName(fn (): string => $this->siteName())
            ->login()
            ->passwordReset()
            ->authPasswordBroker('admins')
            ->profile(EditProfile::class, isSimple: false)
            ->authGuard('admin')
            // Without this, Filament treats a policy method it cannot find as
            // ALLOW (see Filament\get_authorization_response): a resource whose
            // policy is missing an ability silently becomes open to every
            // active admin. Strict mode turns that into a LogicException
            // instead, so the gap surfaces in development rather than in
            // production. Every ability this panel actually resolves —
            // viewAny, view, create, update, delete, deleteAny, restore,
            // restoreAny, forceDelete, forceDeleteAny — is implemented on
            // ContentPolicy and ContactMessagePolicy. `reorder` and
            // `replicate` are deliberately absent: no table sets a reorder
            // column and no ReplicateAction exists, so neither is ever
            // inspected. DriverPolicy and TransportationBookingPolicy
            // implement the same set, plus the transportation module's own
            // lifecycle abilities (review, confirm, assignDriver, complete,
            // cancel), which its actions check explicitly.
            ->strictAuthorization()
            ->colors([
                'primary' => Color::Amber,
            ])
            ->navigationGroups($this->navigationGroups())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            // The dashboard lists its own widgets (see Dashboard::getWidgets);
            // Filament's stock account/info cards are deliberately not
            // registered — the account menu still carries profile and logout.
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => Blade::render("@livewire('admin-locale-switcher')"),
            )
            ->renderHook(
                TablesRenderHook::TOOLBAR_SEARCH_AFTER,
                fn (): View => view(
                    'filament.components.table-per-page-select',
                    ['pageOptions' => AccessManagementPage::getAdminTablePageOptions()],
                ),
                scopes: AccessManagementPage::class,
            )
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetAdminLocale::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }

    /**
     * Sidebar group order. Labels are closures so they resolve in the admin's
     * locale at render time (after SetAdminLocale runs), and must match the
     * strings each resource/page returns from getNavigationGroup(). Groups
     * are collapsible by default. Ungrouped items (Dashboard) are always
     * rendered before the first group.
     *
     * @return array<int, NavigationGroup>
     */
    private function navigationGroups(): array
    {
        return [
            NavigationGroup::make()->label(fn (): string => __('admin.cms.navigation_group_content_management')),
            // The journey booking desk — bookings, customer reviews, tour
            // guides — as opposed to the journey catalogue itself, which is
            // editorial and stays under Content Management. Declared here so
            // its position is chosen rather than inherited: a group that no
            // entry in this list matches falls back to sort key
            // count($registeredGroups) in Filament's NavigationManager, which
            // is the very key the first group in this list already holds, so
            // it would sit level with Content Management and be ordered only
            // by the order resources happen to be discovered in.
            NavigationGroup::make()->label(fn (): string => __('admin.journey_bookings.navigation_group')),
            // Transportation sits above Support: the transfer queue and the
            // driver roster are worked on daily, where Support is read when
            // a message comes in.
            NavigationGroup::make()->label(fn (): string => __('admin.transportation.navigation_group')),
            NavigationGroup::make()->label(fn (): string => __('admin.cms.navigation_group_support')),
            NavigationGroup::make()->label(fn (): string => __('admin.cms.navigation_group_marketing')),
            NavigationGroup::make()->label(fn (): string => __('admin.cms.navigation_group_settings')),
        ];
    }

    /**
     * The uploaded site logo, if an admin has set one on Site Settings.
     * Returning null here makes Filament render the brand name instead —
     * see siteName().
     */
    private function siteLogoUrl(): ?string
    {
        return Setting::query()->where('key', 'site_logo')->first()?->localizedImageUrl();
    }

    /**
     * The name shown in the navbar when no logo is uploaded: the Site Name
     * from Site Settings, falling back to config('app.name') only when that
     * setting is blank or missing.
     */
    private function siteName(): string
    {
        $name = Setting::query()->where('key', 'site_name')->value('value');

        return filled($name) ? (string) $name : (string) config('app.name');
    }
}
