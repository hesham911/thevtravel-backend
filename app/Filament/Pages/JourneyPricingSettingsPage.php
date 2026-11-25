<?php

namespace App\Filament\Pages;

use App\Actions\Journeys\UpdateJourneyPricingSettings;
use App\Exceptions\Journeys\JourneyFinanceException;
use App\Models\JourneyPricingSetting;
use App\Support\Pricing\Egp;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * The one exchange rate every journey price is calculated through: how many
 * Egyptian pounds a dollar buys.
 *
 * Under the Journeys navigation group rather than Settings, because it
 * belongs to this operation and not to the website — and behind its own
 * `journey_pricing.*` permissions, because it decides what every future
 * customer is charged from the moment it changes.
 *
 * The page never writes the value itself. Saving calls
 * UpdateJourneyPricingSettings, which re-checks the permission, refuses zero
 * and negative, and writes the trail — so a crafted Livewire request reaches
 * exactly the same rules a click does.
 *
 * An empty field is a real state, not a missing one: it means no rate is
 * configured, and quoting is then refused rather than a rate being guessed.
 * The page says so plainly, because an administrator who leaves it blank has
 * to know that no journey can be booked.
 *
 * @property-read Schema $form
 */
class JourneyPricingSettingsPage extends Page
{
    protected string $view = 'filament.pages.journey-pricing-settings-page';

    protected static ?string $slug = 'journey-pricing-settings';

    protected static ?int $navigationSort = 6;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('admin.journey_pricing.navigation_label');
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return Heroicon::OutlinedCurrencyDollar;
    }

    public static function getNavigationGroup(): ?string
    {
        // Declared explicitly, and matching the group the panel registers.
        // An undeclared group ties with the first one and lands wherever
        // discovery order happens to put it.
        return __('admin.journey_bookings.navigation_group');
    }

    public static function canAccess(): bool
    {
        return auth('admin')->check()
            && (bool) auth('admin')->user()?->can('viewAny', JourneyPricingSetting::class);
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.journey_pricing.settings_title');
    }

    public function getSubheading(): ?string
    {
        return __('admin.journey_pricing.settings_description');
    }

    public function mount(): void
    {
        $this->form->fill([
            'egp_per_usd' => Egp::parseRate(JourneyPricingSetting::current()->egp_per_usd),
        ]);
    }

    public function canUpdate(): bool
    {
        return (bool) auth('admin')->user()?->can('update', JourneyPricingSetting::class);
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
        $admin = auth('admin')->user();

        // Checked here as well as in the action: the action is the authority,
        // and this only turns its refusal into a notification instead of an
        // error page.
        if ($admin === null || ! $this->canUpdate()) {
            Notification::make()
                ->title(__('admin.journey_pricing.settings_unauthorized'))
                ->danger()
                ->send();

            return;
        }

        $state = $this->form->getState();

        try {
            app(UpdateJourneyPricingSettings::class)->handle($admin, $state['egp_per_usd'] ?? null);
        } catch (JourneyFinanceException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        // Re-filled from what was persisted, so the field shows the stored
        // value rather than whatever was typed.
        $this->mount();

        Notification::make()
            ->title(__('admin.journey_pricing.settings_saved'))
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
                ->visible(fn (): bool => $this->canUpdate()),
        ];
    }

    /** @return array<int, Component> */
    private function fieldComponents(): array
    {
        $editable = $this->canUpdate();

        return [
            Placeholder::make('exchange_rate_status')
                ->hiddenLabel()
                ->content(function (): string {
                    $rate = JourneyPricingSetting::egpPerUsd();

                    return $rate === null
                        ? __('admin.journey_pricing.exchange_rate_not_configured')
                        : __('admin.journey_pricing.exchange_rate_configured_notice', [
                            'rate' => Egp::format($rate),
                        ]);
                }),

            TextInput::make('egp_per_usd')
                ->label(__('admin.journey_pricing.field_egp_per_usd'))
                ->helperText(__('admin.journey_pricing.field_egp_per_usd_helper'))
                ->numeric()
                ->suffix('EGP')
                // Greater than zero, not "at least zero": zero is a division
                // by zero rather than a cheap rate. The action refuses it
                // too, which is where the rule actually lives.
                ->minValue(0.0001)
                ->step('0.0001')
                // Deliberately not required: blank is the "not configured"
                // state, and an administrator must be able to return to it.
                ->nullable()
                ->disabled(! $editable)
                ->dehydrated($editable),
        ];
    }
}
