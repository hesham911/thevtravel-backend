<?php

namespace App\Http\Resources\Api\Public\Journeys;

use App\Models\Destination;
use App\Models\Interest;
use App\Support\Media\ContentIcon;
use App\Support\Media\PublicMediaUrl;
use Illuminate\Support\Collection;

/**
 * The catalogue's filter vocabulary: the destinations and interests the
 * /journeys controls offer, each with the number of published journeys
 * behind it, plus the home page's destination cards.
 *
 * Matching is on the slug, never on the translated name, so a filter a
 * visitor picked in French still resolves after the name is edited — and
 * a URL carrying ?destination=luxor means the same thing in every
 * language.
 */
final class JourneyFilterResource
{
    /**
     * @param  Collection<int, Destination>  $destinations
     * @return list<array{slug: string, name: ?string, journeys_count: int}>
     */
    public static function destinations(Collection $destinations, string $locale): array
    {
        return $destinations->map(fn (Destination $destination): array => [
            'slug' => $destination->slug,
            'name' => JourneyCardResource::translationOf($destination, 'name', $locale),
            'journeys_count' => (int) ($destination->published_journeys_count ?? 0),
        ])->values()->all();
    }

    /**
     * @param  Collection<int, Interest>  $interests
     * @return list<array<string, mixed>>
     */
    public static function interests(Collection $interests, string $locale): array
    {
        return $interests->map(fn (Interest $interest): array => [
            'slug' => $interest->slug,
            'name' => JourneyCardResource::translationOf($interest, 'name', $locale),
            // The legacy slug, plus the uploaded artwork the chip actually
            // draws — see ContentIcon. A chip with no upload draws no mark.
            'icon' => $interest->icon,
            ...ContentIcon::payload($interest),
            'journeys_count' => (int) ($interest->published_journeys_count ?? 0),
        ])->values()->all();
    }

    /**
     * The home page's "Popular destinations" cards — the same destinations,
     * with the photo and alt text that row needs. The card's link is the
     * catalogue filtered by this destination; there is no destination page.
     *
     * @param  Collection<int, Destination>  $destinations
     * @return list<array<string, mixed>>
     */
    public static function destinationCards(Collection $destinations, string $locale): array
    {
        return $destinations->map(fn (Destination $destination): array => [
            'slug' => $destination->slug,
            'name' => JourneyCardResource::translationOf($destination, 'name', $locale),
            'journeys_count' => (int) ($destination->published_journeys_count ?? 0),
            'image' => [
                'url' => PublicMediaUrl::make($destination->getFirstMedia('image')?->getFullUrl()),
                'alt' => JourneyCardResource::translationOf($destination, 'image_alt', $locale),
            ],
            'journeys_path' => '/journeys?destination='.$destination->slug,
        ])->values()->all();
    }
}
