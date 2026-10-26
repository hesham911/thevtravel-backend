<?php

namespace App\Content;

use App\Support\Journeys\JourneyIcon;

/**
 * The icon slugs a Website Content card may use.
 *
 * Every slug exists in the frontend's own AppIcon component
 * (vtravel-design/components/AppIcon.vue), so an admin picks one from a
 * select rather than typing a free string and a card can never reference an
 * icon the site has no artwork for.
 *
 * The journey catalogue already publishes that vocabulary for its own cards
 * (JourneyIcon), so this list extends it rather than keeping a second copy:
 * the extras are the slugs only the editorial pages draw — the About page's
 * philosophy, process and values marks, and the Contact page's channels.
 */
final class ContentIcons
{
    /**
     * Slugs the editorial pages use that a journey never does.
     *
     * @var array<string, string> slug => English label
     */
    private const EXTRA = [
        'lock' => 'Padlock',
        'people-pin' => 'Person with pin',
        'ear' => 'Ear',
        'whatsapp' => 'WhatsApp',
        'mail' => 'Envelope',
        'send' => 'Paper plane',
        'dots' => 'Ellipsis',
        'refresh' => 'Arrow circling back',
        'chevron-right' => 'Chevron',
        'play' => 'Play',
    ];

    /** @return array<string, string> slug => label, for a Filament select. */
    public static function options(): array
    {
        $options = JourneyIcon::contentOptions() + self::EXTRA;

        asort($options);

        return $options;
    }

    public static function supports(?string $slug): bool
    {
        return $slug !== null && array_key_exists($slug, self::options());
    }
}
