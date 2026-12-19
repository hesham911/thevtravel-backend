<?php

namespace App\Support\Media;

/**
 * The one place that decides whether an itinerary video address is one the
 * website can play.
 *
 * The frontend renders the video in an `<iframe>`, so the address an editor
 * types decides what document the visitor's browser loads from a third party.
 * That makes this a trust boundary rather than a formatting preference: the
 * address is parsed, its host is compared against an exact list, and its video
 * id is checked against the shape the provider actually issues. Anything else
 * — another provider, a direct media file, a `javascript:` scheme, a host that
 * merely contains "youtube" — is refused at the point of saving, so an
 * address that could not have played never reaches the API or the page.
 *
 * Host comparison is equality, never a suffix or substring test.
 * `youtube.com.example.com` and `notyoutube.com` are example.com and
 * notyoutube.com. Credentials (`https://youtube.com@example.com/`) and an
 * explicit port are refused too, because both are ways of writing an address
 * that reads as one origin and resolves to another.
 *
 * Mirrors utils/journeyMedia.js in the frontend, which builds the embed URL
 * from the same rules. Change both together.
 */
class JourneyVideoUrl
{
    /** Exact hosts, lowercased. A host not written here is not a provider. */
    private const YOUTUBE_WATCH_HOSTS = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'youtube-nocookie.com',
        'www.youtube-nocookie.com',
    ];

    private const YOUTUBE_SHORT_HOSTS = ['youtu.be', 'www.youtu.be'];

    private const VIMEO_PAGE_HOSTS = ['vimeo.com', 'www.vimeo.com'];

    private const VIMEO_PLAYER_HOSTS = ['player.vimeo.com'];

    /** A YouTube id is exactly eleven characters of its own alphabet. */
    private const YOUTUBE_ID = '/^[A-Za-z0-9_-]{11}$/';

    /** A Vimeo id is digits only. */
    private const VIMEO_ID = '/^[0-9]{6,12}$/';

    /**
     * Whether the address is a YouTube or Vimeo link the website can embed.
     *
     * A blank value is *not* this class's concern: the field is optional, and
     * `nullable` decides that before the rule runs.
     */
    public static function isSupported(?string $url): bool
    {
        return static::provider($url) !== null;
    }

    /**
     * Which provider the address belongs to — `youtube`, `vimeo`, or null when
     * it is not a supported address at all.
     */
    public static function provider(?string $url): ?string
    {
        $parts = static::safeParts($url);

        if ($parts === null) {
            return null;
        }

        [$host, $path, $query] = $parts;

        if (in_array($host, self::YOUTUBE_WATCH_HOSTS, true) || in_array($host, self::YOUTUBE_SHORT_HOSTS, true)) {
            return static::youtubeId($host, $path, $query) === null ? null : 'youtube';
        }

        if (in_array($host, self::VIMEO_PAGE_HOSTS, true) || in_array($host, self::VIMEO_PLAYER_HOSTS, true)) {
            return static::vimeoId($host, $path) === null ? null : 'vimeo';
        }

        return null;
    }

    /**
     * Host, path segments and query pairs — but only for an ordinary absolute
     * http(s) address with no credentials and no explicit port.
     *
     * @return array{0: string, 1: list<string>, 2: array<string, string>}|null
     */
    private static function safeParts(?string $url): ?array
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }

        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        $host = rtrim(strtolower($parts['host']), '.');

        $path = array_values(array_filter(
            explode('/', $parts['path'] ?? ''),
            static fn (string $segment): bool => $segment !== '',
        ));

        $query = [];

        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        return [$host, $path, array_filter($query, 'is_string')];
    }

    /**
     * @param  list<string>  $path
     * @param  array<string, string>  $query
     */
    private static function youtubeId(string $host, array $path, array $query): ?string
    {
        $id = null;

        if (in_array($host, self::YOUTUBE_SHORT_HOSTS, true)) {
            // youtu.be/ID — the id is the whole path.
            $id = count($path) === 1 ? $path[0] : null;
        } elseif (count($path) === 1 && $path[0] === 'watch') {
            // youtube.com/watch?v=ID
            $id = $query['v'] ?? null;
        } elseif (count($path) === 2 && in_array($path[0], ['embed', 'shorts'], true)) {
            // youtube.com/embed/ID and youtube.com/shorts/ID
            $id = $path[1];
        }

        return $id !== null && preg_match(self::YOUTUBE_ID, $id) === 1 ? $id : null;
    }

    /**
     * @param  list<string>  $path
     */
    private static function vimeoId(string $host, array $path): ?string
    {
        $id = null;

        if (in_array($host, self::VIMEO_PLAYER_HOSTS, true)) {
            // player.vimeo.com/video/ID
            $id = count($path) === 2 && $path[0] === 'video' ? $path[1] : null;
        } elseif (count($path) === 1 || count($path) === 2) {
            // vimeo.com/ID and vimeo.com/ID/HASH — the second segment is the
            // token on an unlisted video, not part of the id.
            $id = $path[0];
        }

        return $id !== null && preg_match(self::VIMEO_ID, $id) === 1 ? $id : null;
    }
}
