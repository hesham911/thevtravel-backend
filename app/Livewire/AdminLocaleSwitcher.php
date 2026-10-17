<?php

namespace App\Livewire;

use App\Models\Admin;
use Illuminate\View\View;
use Livewire\Component;

class AdminLocaleSwitcher extends Component
{
    private const SUPPORTED_LOCALES = ['ar', 'en'];

    public function switchLocale(string $locale): void
    {
        if (! in_array($locale, self::SUPPORTED_LOCALES, strict: true)) {
            return;
        }

        session(['admin_locale' => $locale]);

        // Persist the choice so it survives this session. A guest hitting the
        // switcher (a panel page that renders it while logged out) still gets
        // the session change and simply has nothing to persist to.
        /** @var Admin|null $admin */
        $admin = auth('admin')->user();
        $admin?->update(['locale' => $locale]);

        $this->redirect(request()->header('Referer') ?: filament()->getHomeUrl());
    }

    public function render(): View
    {
        return view('livewire.admin-locale-switcher');
    }
}
