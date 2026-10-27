<?php

namespace App\Filament\Pages;

use App\Actions\Transportation\UpdateTransportationCommissionSettings;
use App\Exceptions\Transportation\TransportationFinanceException;
use App\Models\TransportationSetting;
use App\Support\Transportation\Money;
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
 * The transportation module's financial configuration: one commission
 * percentage, shared by every driver.
 *
 * Under the Transportation navigation group rather than Settings, because it
 * belongs to this operation and not to the website — and behind its own
 * `transportation_settings.*` permissions, because it decides what every
 * driver is paid from the moment it changes.
 *
 * The page never writes the value itself. Saving calls
 * UpdateTransportationCommissionSettings, which re-checks the permission,
 * validates the range and writes the trail — so a crafted Livewire request
 * reaches exactly the same rules a click does.
 *
 * An empty field is a real state, not a missing one: it means no rate is
 * configured, and completion is then refused rather than paying 0%. The page
 * says so plainly, because an administrator who leaves it blank has to know
 * trips will not complete.
 *
 * @property-read Schema $form
 */
class TransportationSettingsPage extends Page
{
    protected string $view = 'filament.pages.transportation-settings-page';

    protected static ?string $slug = 'transportation-settings';

    protected static ?int $navigationSort = 3;

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('admin.transportation_finance.navigation_settings_label');
    }

    public static function getNavigationIcon(): string|\BackedEnum|null
    {
        return Heroicon::OutlinedBanknotes;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.transportation.navigation_group');
    }

    public static function canAccess(): bool
    {
        return auth('admin')->check()
            && (bool) auth('admin')->user()?->can('viewAny', TransportationSetting::class);
    }

    public function getTitle(): string|Htmlable
    {
        return __('admin.transportation_finance.settings_title');
    }

    public function getSubheading(): ?string
    {
        return __('admin.transportation_finance.settings_description');
    }

    public function mount(): void
    {
        $this->form->fill([
            'driver_commission_percentage' => Money::parse(
                TransportationSetting::current()->driver_commission_percentage
            ),
        ]);
    }

    public function canUpdate(): bool
    {
        return (bool) auth('admin')->user()?->can('update', TransportationSetting::class);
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
                ->title(__('admin.transportation_finance.settings_unauthorized'))
                ->danger()
                ->send();

            return;
        }

        $state = $this->form->getState();

        try {
            app(UpdateTransportationCommissionSettings::class)->handle(
                $admin,
                $state['driver_commission_percentage'] ?? null,
            );
        } catch (TransportationFinanceException $exception) {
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
            ->title(__('admin.transportation_finance.settings_saved'))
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
            Placeholder::make('commission_status')
                ->hiddenLabel()
                ->content(function (): string {
                    $percentage = TransportationSetting::commissionPercentage();

                    return $percentage === null
                        ? __('admin.transportation_finance.commission_not_configured')
                        : __('admin.transportation_finance.commission_configured_notice', [
                            'percentage' => Money::format($percentage),
                        ]);
                }),

            TextInput::make('driver_commission_percentage')
                ->label(__('admin.transportation_finance.field_commission_percentage'))
                ->helperText(__('admin.transportation_finance.commission_percentage_helper'))
                ->numeric()
                ->suffix('%')
                ->minValue(0)
                ->maxValue(100)
                // Deliberately not required: blank is the "not configured"
                // state, and an administrator must be able to return to it.
                ->nullable()
                ->disabled(! $editable)
                ->dehydrated($editable),
        ];
    }
}
