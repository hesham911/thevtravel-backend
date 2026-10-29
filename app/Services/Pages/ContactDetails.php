<?php

namespace App\Services\Pages;

use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * The contact details the public site actually shows: the two email
 * addresses and the social links, read from their single source of truth —
 * the `general` and `social` Settings the Site Settings page edits.
 *
 * The phone numbers, office address, working hours and map link that used to
 * be served alongside them were retired with the Contact Info settings tab:
 * no page on the site displayed them, so publishing them kept a contract
 * alive that nothing consumed. Their Setting rows are still in the database,
 * simply no longer read here.
 */
class ContactDetails
{
    /** @var list<string> */
    private const SETTING_KEYS = [
        'contact_email',
        'support_email',
    ];

    /**
     * @return array{
     *     email: ?string,
     *     support_email: ?string,
     *     social_media: list<array{platform: string, url: string}>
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
            'email' => $this->filledValue($settings->get('contact_email')),
            // Where help with an existing booking goes, as opposed to a new
            // enquiry — the Contact page offers both.
            'support_email' => $this->filledValue($settings->get('support_email')),
            'social_media' => $settings
                ->filter(fn (?string $value, string $key): bool => str_starts_with($key, 'social_') && filled($value))
                ->map(fn (string $url, string $key): array => [
                    'platform' => Str::after($key, 'social_'),
                    'url' => $url,
                ])
                ->values()
                ->all(),
        ];
    }

    private function filledValue(?string $value): ?string
    {
        return filled($value) ? $value : null;
    }
}
