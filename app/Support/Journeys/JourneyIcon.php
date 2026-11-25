<?php

namespace App\Support\Journeys;

/**
 * The icon slugs the public frontend can actually draw.
 *
 * Every slug here exists in the frontend's own AppIcon component
 * (vtravel-design/components/AppIcon.vue); an admin picks one from a select
 * rather than typing a free string, so a journey can never reference an
 * icon the site has no artwork for. Grouped by where each one is offered,
 * because the lists a journey edits have different vocabularies.
 */
final class JourneyIcon
{
    /**
     * Offered on a journey's feature / included / good-to-know cards.
     *
     * @var array<string, string> slug => English label
     */
    private const CONTENT = [
        'sun' => 'Sun',
        'sunrise' => 'Sunrise',
        'moon' => 'Moon',
        'camera' => 'Camera',
        'crown' => 'Crown',
        'community' => 'Group of people',
        'people' => 'People',
        'person' => 'Person',
        'car' => 'Car',
        'pin' => 'Map pin',
        'map' => 'Map',
        'compass' => 'Compass',
        'globe' => 'Globe',
        'ticket' => 'Ticket',
        'bottle' => 'Water bottle',
        'clock' => 'Clock',
        'calendar' => 'Calendar',
        'walk' => 'Walking',
        'hat' => 'Sun hat',
        'list' => 'List',
        'checklist' => 'Checklist',
        'check' => 'Check',
        'minus' => 'Minus',
        'shield' => 'Shield',
        'heart' => 'Heart',
        'leaf' => 'Leaf',
        'landmark' => 'Landmark',
        'sailboat' => 'Sailboat',
        'mountain' => 'Mountain',
        'snorkel' => 'Snorkelling',
        'relax' => 'Relaxing',
        'suitcase' => 'Suitcase',
        'headset' => 'Headset',
        'chat' => 'Chat',
        'help-circle' => 'Help',
        'search' => 'Search',
        'booking-calendar' => 'Booking calendar',
        'image' => 'Photo',
        'star' => 'Star',
        'home' => 'Home',
        'card' => 'Card',
        'protect' => 'Protection',
    ];

    /**
     * Offered on an interest, whose chip the catalogue filter renders.
     *
     * @var array<string, string>
     */
    private const INTEREST = [
        'landmark' => 'Landmark',
        'sailboat' => 'Sailboat',
        'mountain' => 'Mountain',
        'snorkel' => 'Snorkelling',
        'relax' => 'Relaxing',
        'people' => 'People',
        'community' => 'Group of people',
        'sun' => 'Sun',
        'compass' => 'Compass',
        'leaf' => 'Leaf',
        'heart' => 'Heart',
        'camera' => 'Camera',
    ];

    /** @return array<string, string> slug => label, for a Filament select. */
    public static function contentOptions(): array
    {
        return self::CONTENT;
    }

    /** @return array<string, string> */
    public static function interestOptions(): array
    {
        return self::INTEREST;
    }

    public static function isContentIcon(?string $slug): bool
    {
        return $slug !== null && array_key_exists($slug, self::CONTENT);
    }

    public static function isInterestIcon(?string $slug): bool
    {
        return $slug !== null && array_key_exists($slug, self::INTEREST);
    }
}
