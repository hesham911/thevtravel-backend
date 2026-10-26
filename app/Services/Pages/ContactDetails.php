<?php

namespace App\Services\Pages;

use App\Models\Setting;
use App\Services\Localization\ArrayLocalizer;
use App\Support\Localization\PublicLocales;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

class ContactDetails
{
    /** @var list<string> */
    private const SETTING_KEYS = [
        'contact_phones',
        'contact_phone',
        'contact_email',
        'support_email',
        'contact_address',
        'contact_working_hours',
        'contact_working_hours_from_day',
        'contact_working_hours_to_day',
        'contact_working_hours_from_time',
        'contact_working_hours_to_time',
        'contact_map_url',
    ];

    /**
     * @return array{
     *     phones: list<string>,
     *     email: ?string,
     *     support_email: ?string,
     *     address: ?string,
     *     working_hours: array{from_day: ?string, to_day: ?string, from_time: ?string, to_time: ?string},
     *     social_media: list<array{platform: string, url: string}>,
     *     map_url: ?string
     * }
     */
    public function publicData(): array
    {
        $settings = Setting::query()
            ->where('is_public', true)
            ->where(function ($query): void {
                $query->whereIn('key', self::SETTING_KEYS)
                    ->orWhere('key', 'like', 'social\_%');
            })
            ->pluck('value', 'key');

        return [
            'phones' => $this->phones($settings),
            'email' => $this->filledValue($settings->get('contact_email')),
            // Where help with an existing booking goes, as opposed to a new
            // enquiry — the Contact page offers both.
            'support_email' => $this->filledValue($settings->get('support_email')),
            'address' => $this->localizedAddress($settings->get('contact_address')),
            'working_hours' => [
                'from_day' => $this->localizedWeekday($settings->get('contact_working_hours_from_day')),
                'to_day' => $this->localizedWeekday($settings->get('contact_working_hours_to_day')),
                'from_time' => $this->twelveHourTime($settings->get('contact_working_hours_from_time')),
                'to_time' => $this->twelveHourTime($settings->get('contact_working_hours_to_time')),
            ],
            'social_media' => $settings
                ->filter(fn (?string $value, string $key): bool => str_starts_with($key, 'social_') && filled($value))
                ->map(fn (string $url, string $key): array => [
                    'platform' => Str::after($key, 'social_'),
                    'url' => $url,
                ])
                ->values()
                ->all(),
            'map_url' => $this->filledValue($settings->get('contact_map_url')),
        ];
    }

    /** @param  Collection<string, string|null>  $settings
     * @return list<string>
     */
    private function phones(Collection $settings): array
    {
        $decoded = json_decode((string) $settings->get('contact_phones'), true);

        if (is_array($decoded)) {
            return collect($decoded)
                ->filter(fn (mixed $phone): bool => is_string($phone) && filled($phone))
                ->values()
                ->all();
        }

        $legacyPhone = $this->filledValue($settings->get('contact_phone'));

        return $legacyPhone === null ? [] : [$legacyPhone];
    }

    /**
     * The address is stored as a bilingual {"en", "ar"} JSON value and
     * resolved for the request locale; a row still holding the plain string
     * it was seeded with before the key became bilingual is the English
     * address, and Arabic falls back to it while no Arabic address is set.
     */
    private function localizedAddress(?string $value): ?string
    {
        $decoded = json_decode((string) $value, true);

        if (is_array($decoded)) {
            $localized = app(ArrayLocalizer::class)->localize(['value' => $decoded])['value'];
            $value = filled($localized) ? $localized : ($decoded['en'] ?? null);
        }

        return $this->filledValue(is_string($value) ? $value : null);
    }

    /**
     * Weekdays are stored as the lowercase English key the admin select
     * writes (`sunday`) and served as-is in the default locale so the
     * English contract is unchanged; other locales get the translated name
     * from the shared weekday strings the admin select itself uses. A value
     * with no translation is passed through rather than dropped.
     */
    private function localizedWeekday(?string $value): ?string
    {
        $value = $this->filledValue($value);

        if ($value === null || app()->getLocale() === PublicLocales::default()) {
            return $value;
        }

        $translationKey = "admin.cms.weekdays.{$value}";

        return Lang::has($translationKey) ? __($translationKey) : $value;
    }

    /**
     * Working hours are stored as 24-hour HH:MM (what the admin TimePicker
     * writes) and presented in 12-hour form, with the meridiem translated
     * for the request locale (AM/PM, ص/م). An unparseable value is passed
     * through as-is rather than dropped.
     */
    private function twelveHourTime(?string $value): ?string
    {
        $value = $this->filledValue($value);

        if ($value === null) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('H:i', $value)
                ->locale(app()->getLocale())
                ->translatedFormat('h:i A');
        } catch (\Throwable) {
            return $value;
        }
    }

    private function filledValue(?string $value): ?string
    {
        return filled($value) ? $value : null;
    }
}
